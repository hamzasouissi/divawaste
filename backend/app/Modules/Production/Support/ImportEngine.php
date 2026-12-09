<?php

namespace App\Modules\Production\Support;

use App\Modules\Catalog\Models\WasteType;
use App\Modules\Identity\Authorization\AccessResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Production\Models\Article;
use App\Modules\Production\Models\CustomerOrder;
use App\Modules\Production\Models\CustomerOrderInvoice;
use App\Modules\Production\Models\CuttingSpread;
use App\Modules\Production\Models\ProducedLot;
use App\Modules\Production\Models\ProductionClient;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionOrderExpense;
use App\Modules\Production\Models\ProductionSupplier;
use App\Modules\Production\Models\RawMaterial;
use App\Modules\Production\Models\RawMaterialBatch;
use App\Modules\Production\Models\Size;
use App\Modules\Production\Models\SizeGrid;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Models\Zone;
use App\Modules\Tenancy\Models\ExchangeRate;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Waste\Actions\CreateWasteLot;
use App\Modules\Waste\Models\WasteLot;
use App\Modules\Waste\Models\WasteLotEvent;
use App\Modules\Waste\Requests\StoreWasteLotRequest;
use App\Modules\Waste\Support\LotCost;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;

/**
 * Brings the production reference in from any spreadsheet. Nothing is assumed about the file: each target says which
 * pieces of information it needs, the user says in which column each one is (a first guess is made from the headings),
 * and every line is checked before anything is written.
 *
 * A line updates the record that has the same key (code, reference, number) or creates it. What a line points to — the
 * client of an order, the supplier of a material, the article of an OF — is created on the way when it does not exist,
 * so a single flat export of an ERP is enough. Importing the same file twice changes nothing the second time.
 *
 * The targets that describe what happened (received lots, consumptions, produced lots, expenses, invoices) are stricter:
 * the material, the OF or the order they name must already exist, and a received lot named on a consumption must be a
 * lot of that material. An unknown one is an error on its line — nothing is created or chosen in its place.
 */
final class ImportEngine
{
    /**
     * For each target: field => [type, required]. The order is the order of the columns in the template.
     *
     * @var array<string, array<string, array{string, bool}>>
     */
    public const TARGETS = [
        'clients' => ['code' => ['text', false], 'name' => ['text', true], 'country_code' => ['text', false], 'contact_name' => ['text', false], 'email' => ['text', false], 'phone' => ['text', false]],
        'suppliers' => ['code' => ['text', false], 'name' => ['text', true], 'country_code' => ['text', false], 'contact_name' => ['text', false], 'email' => ['text', false], 'phone' => ['text', false]],
        'materials' => ['reference' => ['text', true], 'name' => ['text', false], 'category' => ['text', false], 'supplier' => ['text', false], 'unit' => ['text', false], 'color_label' => ['text', false],
            'grammage_gsm' => ['decimal', false], 'grammage_estimated' => ['text', false], 'width_cm' => ['decimal', false], 'nature' => ['text', false], 'unit_weight_kg' => ['decimal', false], 'waste_type' => ['text', false], 'batch_number' => ['text', false], 'received_on' => ['date', false], 'batch_quantity' => ['decimal', false],
            // Sent by the client (work "à façon"): no cost to the company. Else what it last paid for it, with its currency and date.
            'supplied_by_client' => ['text', false], 'reference_price' => ['decimal', false], 'reference_price_currency' => ['text', false], 'reference_price_on' => ['date', false],
            // Where an ERP took it: a purchase invoice, a purchase order, the supplier's last price.
            'reference_price_source' => ['text', false]],
        'articles' => ['reference' => ['text', true], 'name' => ['text', false], 'family' => ['text', false], 'client' => ['text', false], 'material' => ['text', false], 'quantity_per_piece' => ['decimal', false]],
        'orders' => ['order_number' => ['text', true], 'client' => ['text', true], 'article' => ['text', true], 'quantity' => ['integer', true], 'unit_price' => ['decimal', false],
            'ordered_on' => ['date', false], 'due_on' => ['date', false], 'currency' => ['text', false], 'status' => ['text', false]],
        'manufacturing_orders' => ['order_number' => ['text', true], 'article' => ['text', true], 'quantity_planned' => ['integer', true], 'quantity_produced' => ['integer', false],
            'customer_order' => ['text', false], 'client' => ['text', false], 'started_on' => ['date', false], 'finished_on' => ['date', false],
            'step' => ['text', false], 'site' => ['text', false], 'pieces_done' => ['integer', false], 'material' => ['text', false], 'consumed_quantity' => ['decimal', false], 'batch_number' => ['text', false],
            'status' => ['text', false]],
        // The pieces of each size of an OF: one line per OF and size.
        'of_sizes' => ['manufacturing_order' => ['text', true], 'size' => ['text', true], 'quantity' => ['integer', true]],
        // The spreads (matelas) of an OF: a fabric, the length of a layer, its layers, its laize.
        'spreads' => ['manufacturing_order' => ['text', true], 'material' => ['text', true], 'length_m' => ['decimal', true], 'layers_planned' => ['integer', true],
            'layers_done' => ['integer', false], 'width_cm' => ['decimal', false], 'grammage_gsm' => ['decimal', false], 'efficiency_pct' => ['decimal', false],
            'cut_on' => ['date', false], 'notes' => ['text', false], 'external_reference' => ['text', false]],
        'received_lots' => ['material' => ['text', true], 'batch_number' => ['text', true], 'supplier' => ['text', false], 'supplier_batch_reference' => ['text', false], 'received_on' => ['date', false],
            'batch_quantity' => ['decimal', false], 'unit_price' => ['decimal', false], 'total_amount' => ['decimal', false], 'delivery_cost' => ['decimal', false], 'currency' => ['text', false],
            'delivery_note' => ['text', false], 'invoice_reference' => ['text', false], 'external_reference' => ['text', false]],
        'consumptions' => ['manufacturing_order' => ['text', true], 'material' => ['text', true], 'consumed_quantity' => ['decimal', true], 'batch_number' => ['text', false],
            'step' => ['text', false], 'site' => ['text', false], 'consumed_on' => ['date', false],
            // What the store delivered to the cutting room for it (the rolls sent there), beside what was consumed.
            'delivered_quantity' => ['decimal', false]],
        'produced_lots' => ['lot_number' => ['text', true], 'manufacturing_order' => ['text', true], 'quantity' => ['integer', true], 'produced_on' => ['date', false], 'status' => ['text', false],
            'delivered_on' => ['date', false], 'step' => ['text', false], 'site' => ['text', false], 'external_reference' => ['text', false]],
        'expenses' => ['manufacturing_order' => ['text', true], 'reference' => ['text', true], 'description' => ['text', true], 'amount' => ['decimal', true], 'category' => ['text', false],
            'incurred_on' => ['date', false], 'supplier' => ['text', false], 'currency' => ['text', false]],
        'invoices' => ['number' => ['text', true], 'customer_order' => ['text', true], 'amount' => ['decimal', true], 'kind' => ['text', false], 'issued_on' => ['date', false],
            'manufacturing_order' => ['text', false], 'currency' => ['text', false]],
        // Exchange rates: 1 unit of the currency is worth `rate` of the other one (the company's when none is said), from a day on.
        'exchange_rates' => ['currency' => ['text', true], 'rate' => ['decimal', true], 'quote_currency' => ['text', false], 'valid_from' => ['date', false]],
        // Waste lots, for any company (not only production): the site and the waste are enough, the rest is optional.
        'waste_lots' => ['site' => ['text', true], 'zone' => ['text', false], 'waste_type' => ['text', true], 'net_weight_kg' => ['decimal', false], 'weight_estimated' => ['text', false],
            'quantity' => ['decimal', false], 'unit' => ['text', false], 'packaging' => ['text', false], 'package_count' => ['integer', false], 'generated_at' => ['date', false],
            'manufacturing_order' => ['text', false], 'step' => ['text', false], 'notes' => ['text', false], 'external_reference' => ['text', false],
            // The raw material the waste is, and how much of it in its unit (2.4 m of a fabric): its cost and its origin.
            'material' => ['text', false], 'material_quantity' => ['decimal', false], 'material_unit' => ['text', false]],
    ];

    /** Targets anyone who creates lots may import; the others belong to who manages production. */
    public const WASTE_TARGETS = ['waste_lots'];

    /** Pieces of information that are money: imported only by who may see amounts. */
    /** Fields of a waste lot that tie it to production: left out for a company that does not follow it. */
    public const PRODUCTION_FIELDS = ['manufacturing_order', 'step'];

    public const MONEY_FIELDS = ['unit_price', 'total_amount', 'delivery_cost', 'currency', 'amount', 'reference_price', 'reference_price_currency'];

    /** Targets that are nothing but money. */
    public const MONEY_TARGETS = ['expenses', 'invoices', 'exchange_rates'];

    /** What a cell of each column looks like, shown next to the column in the wizard. */
    public const EXAMPLES = [
        'nature' => 'Tissu', 'unit_weight_kg' => '0,45', 'reference' => 'DEN-12OZ', 'batch_number' => 'R-2026-0412', 'supplier' => 'Tissages du Nord', 'supplier_batch_reference' => 'TN-88541', 'received_on' => '12/03/2026',
        'batch_quantity' => '1250,5', 'unit_price' => '8,450', 'total_amount' => '10566,725', 'delivery_cost' => '120', 'currency' => 'TND', 'delivery_note' => 'BL-4471',
        'material_quantity' => '2,4', 'material_unit' => 'm',
        'invoice_reference' => 'FA-2026-118', 'manufacturing_order' => 'OF-2026-014', 'material' => 'DEN-12OZ', 'consumed_quantity' => '842,3', 'consumed_on' => '18/03/2026',
        'lot_number' => 'LF-2026-014-A', 'quantity' => '1200', 'produced_on' => '25/03/2026', 'status' => 'livré', 'delivered_on' => '28/03/2026', 'step' => 'Coupe', 'site' => 'NAB',
        'description' => 'Délavage en sous-traitance', 'amount' => '1850', 'category' => 'sous-traitance', 'incurred_on' => '20/03/2026', 'number' => 'FV-2026-0231', 'customer_order' => 'CMD-7781',
        'kind' => 'facture', 'issued_on' => '30/03/2026', 'order_number' => 'OF-2026-014', 'article' => 'JEAN-501', 'client' => 'Maison Dupont', 'quantity_planned' => '1200',
        'zone' => 'Aire de stockage', 'waste_type' => 'Chutes de coupe', 'net_weight_kg' => '125,5', 'weight_estimated' => 'oui / non', 'packaging' => 'Big bag', 'package_count' => '3',
        'generated_at' => '12/03/2026', 'notes' => 'Atelier 2', 'external_reference' => 'ERP-88541',
        'supplied_by_client' => 'oui / non', 'reference_price' => '12,800', 'reference_price_currency' => 'TND', 'reference_price_on' => '02/03/2026',
        'rate' => '3,358', 'quote_currency' => 'TND', 'valid_from' => '01/01/2026',
        'size' => 'M', 'length_m' => '2,35', 'layers_planned' => '40', 'layers_done' => '40', 'efficiency_pct' => '82', 'cut_on' => '14/03/2026',
    ];

    /** Other headings under which a piece of information is commonly found in an export. */
    private const ALIASES = [
        'code' => ['code', 'id', 'identifiant'],
        'name' => ['nom', 'name', 'designation', 'libelle', 'raison sociale', 'description', 'label'],
        'reference' => ['reference', 'ref', 'code', 'code article', 'sku', 'item'],
        // The same word means different things in different files: a number is an OF in an OF file, an order in an order file.
        'manufacturing_orders.order_number' => ['of', 'n of', 'no of', 'num of', 'numero of', 'ordre de fabrication', 'ordre', 'n ordre', 'numero', 'number', 'n', 'no', 'num', 'mo', 'work order'],
        'orders.order_number' => ['commande', 'n commande', 'no commande', 'num commande', 'numero commande', 'order', 'order number', 'po', 'numero', 'number', 'n', 'no', 'num'],
        'customer_order' => ['commande', 'n commande', 'numero commande', 'order', 'order number', 'po', 'customer order'],
        'client' => ['client', 'customer', 'donneur d ordre', 'code client', 'nom client'],
        'supplier' => ['fournisseur', 'supplier', 'vendor', 'code fournisseur'],
        'article' => ['article', 'reference', 'ref', 'code article', 'modele', 'model', 'style', 'item', 'sku'],
        'material' => ['matiere', 'matiere premiere', 'tissu', 'material', 'fabric', 'ref matiere', 'reference matiere', 'code matiere'],
        'quantity' => ['quantite', 'qte', 'quantity', 'qty', 'pieces'],
        'quantity_planned' => ['quantite prevue', 'qte prevue', 'quantite lancee', 'qte lancee', 'planned', 'quantite', 'qte', 'quantity', 'qty'],
        'quantity_produced' => ['quantite produite', 'qte produite', 'produit', 'produced', 'realise', 'quantite realisee'],
        'quantity_per_piece' => ['consommation', 'conso', 'consommation par piece', 'consumption', 'per piece'],
        'consumed_quantity' => ['consommation', 'conso', 'quantite consommee', 'qte consommee', 'consumed', 'consumption'],
        'delivered_quantity' => ['metrage livre', 'metrage livre magasin', 'livre magasin', 'livre a la coupe', 'quantite livree', 'delivered', 'delivered to cutting'],
        'pieces_done' => ['pieces', 'pieces realisees', 'pieces done', 'quantite etape'],
        'ordered_on' => ['date', 'date commande', 'order date'],
        'due_on' => ['echeance', 'date livraison', 'livraison', 'due date', 'delivery date'],
        'started_on' => ['debut', 'date debut', 'lancement', 'date lancement', 'start', 'start date'],
        'finished_on' => ['fin', 'date fin', 'cloture', 'end', 'end date'],
        'received_on' => ['date reception', 'reception', 'received', 'date'],
        'batch_number' => ['lot', 'n lot', 'numero lot', 'lot fournisseur', 'lot tissu', 'lot matiere', 'n lot matiere', 'batch', 'batch number', 'rouleau', 'roll'],
        'batch_quantity' => ['quantite', 'qte', 'quantite recue', 'quantity', 'metrage'],
        'manufacturing_order' => ['of', 'n of', 'no of', 'num of', 'numero of', 'ordre de fabrication', 'ordre', 'mo', 'work order'],
        'received_lots.material' => ['matiere', 'matiere premiere', 'mp', 'reference', 'ref', 'ref matiere', 'reference matiere', 'code matiere', 'tissu', 'material', 'fabric'],
        'supplier_batch_reference' => ['lot fournisseur', 'ref lot fournisseur', 'reference fournisseur', 'n lot fournisseur', 'supplier batch', 'supplier lot'],
        'unit_price' => ['prix unitaire', 'pu', 'pu ht', 'prix', 'prix ht', 'unit price', 'price'],
        'total_amount' => ['montant', 'montant ht', 'total', 'total ht', 'valeur', 'amount', 'total amount'],
        'amount' => ['montant', 'montant ht', 'total', 'total ht', 'amount'],
        'delivery_cost' => ['transport', 'frais de transport', 'frais de livraison', 'frais d approche', 'delivery cost', 'freight'],
        'currency' => ['devise', 'monnaie', 'currency'],
        'delivery_note' => ['bl', 'bon de livraison', 'n bl', 'delivery note'],
        'invoice_reference' => ['facture', 'n facture', 'facture fournisseur', 'invoice', 'supplier invoice'],
        'external_reference' => ['reference externe', 'ref externe', 'id erp', 'external reference', 'external id'],
        'lot_number' => ['lot fabrique', 'n lot fabrique', 'lot', 'n lot', 'numero lot', 'lot produit', 'produced lot', 'batch'],
        'produced_lots.quantity' => ['quantite', 'qte', 'quantite fabriquee', 'pieces', 'quantity', 'qty'],
        'produced_on' => ['date de fabrication', 'date fabrication', 'fabrique le', 'date', 'production date'],
        'delivered_on' => ['date de livraison', 'livre le', 'livraison', 'delivery date'],
        'consumed_on' => ['date de consommation', 'date consommation', 'date', 'consumption date'],
        'incurred_on' => ['date', 'date de la depense', 'expense date'],
        'issued_on' => ['date', 'date facture', 'date d emission', 'invoice date'],
        'status' => ['statut', 'etat', 'status'],
        'category' => ['categorie', 'type', 'nature', 'famille', 'category'],
        'nature' => ['nature de la matiere', 'nature matiere', 'type de matiere', 'type matiere', 'genre', 'kind'],
        'unit_weight_kg' => ['poids unitaire', 'poids unitaire kg', 'poids piece', 'poids par piece', 'unit weight'],
        'description' => ['description', 'libelle', 'designation', 'objet'],
        'expenses.reference' => ['piece', 'n piece', 'justificatif', 'reference', 'ref', 'facture', 'n facture', 'document'],
        'number' => ['n facture', 'numero facture', 'facture', 'numero', 'n', 'invoice number', 'number'],
        'kind' => ['type', 'nature', 'kind'],
        'unit' => ['unite', 'unit', 'um'],
        'color_label' => ['couleur', 'coloris', 'color', 'colour', 'pantone'],
        'grammage_gsm' => ['grammage', 'gsm', 'g m2', 'poids'],
        'grammage_estimated' => ['grammage estime', 'grammage estimated'],
        'width_cm' => ['laize', 'largeur', 'width', 'laize cm', 'largeur cm'],
        'family' => ['famille', 'family', 'categorie', 'category', 'type'],
        'country_code' => ['pays', 'country', 'code pays'],
        'contact_name' => ['contact', 'interlocuteur', 'contact name'],
        'email' => ['email', 'e mail', 'mail', 'courriel'],
        'phone' => ['telephone', 'tel', 'phone', 'mobile', 'gsm'],
        'step' => ['etape', 'operation', 'phase', 'atelier', 'step', 'stage'],
        'zone' => ['zone', 'emplacement', 'zone de stockage', 'lieu de stockage', 'stockage', 'location', 'area'],
        'waste_type' => ['type de dechet', 'dechet', 'dechets', 'type', 'nature', 'nature du dechet', 'code dechet', 'categorie', 'waste type', 'waste'],
        'net_weight_kg' => ['poids', 'poids kg', 'poids net', 'poids net kg', 'kg', 'masse', 'tonnage', 'weight', 'net weight', 'weight kg'],
        'weight_estimated' => ['estime', 'poids estime', 'estimation', 'estimated', 'pese'],
        'waste_lots.quantity' => ['quantite', 'qte', 'quantity', 'qty', 'nombre', 'volume'],
        'waste_lots.material_quantity' => ['quantite matiere', 'qte matiere', 'quantite de matiere', 'material quantity', 'metrage', 'longueur'],
        'waste_lots.material_unit' => ['unite matiere', 'unite de la matiere', 'material unit'],
        'packaging' => ['emballage', 'conditionnement', 'contenant', 'packaging', 'container'],
        'package_count' => ['nombre de colis', 'nb colis', 'colis', 'nombre d emballages', 'nb emballages', 'sacs', 'nb sacs', 'balles', 'packages', 'bags'],
        'generated_at' => ['date', 'date du lot', 'date de production', 'produit le', 'date de generation', 'date creation', 'date de creation', 'generated', 'date generated'],
        'notes' => ['notes', 'note', 'remarque', 'remarques', 'commentaire', 'commentaires', 'observations', 'comment', 'comments'],
        'waste_lots.external_reference' => ['reference', 'ref', 'n lot', 'numero lot', 'lot', 'reference externe', 'ref externe', 'id erp', 'external reference', 'external id', 'id'],
        'site' => ['site', 'usine', 'unite de production', 'plant', 'factory'],
        'size' => ['taille', 'size', 'pointure', 'lib taille'],
        'of_sizes.quantity' => ['quantite', 'qte', 'quantity', 'qty', 'pieces'],
        'length_m' => ['longueur', 'longueur matelas', 'longueur du matelas', 'longueur placement', 'length', 'marker length'],
        'layers_planned' => ['plis', 'nombre de plis', 'nb plis', 'couches', 'nombre de couches', 'layers', 'plies'],
        'layers_done' => ['plis realises', 'couches realisees', 'plis coupes', 'layers done'],
        'efficiency_pct' => ['efficience', 'rendement', 'efficience placement', 'efficiency', 'marker efficiency'],
        'cut_on' => ['date de coupe', 'date coupe', 'coupe le', 'date', 'cut date'],
        'spreads.external_reference' => ['n matelas', 'numero matelas', 'matelas', 'reference externe', 'ref externe', 'id erp', 'external reference'],
        'spreads.notes' => ['observations', 'remarques', 'notes', 'commentaire'],
        'supplied_by_client' => ['fourni par le client', 'fourni client', 'matiere client', 'client supplied', 'supplied by client'],
        'reference_price' => ['prix de reference', 'prix reference', 'dernier prix', 'prix d achat', 'prix achat', 'reference price', 'last price', 'purchase price'],
        'reference_price_currency' => ['devise du prix', 'devise prix', 'devise', 'monnaie', 'currency'],
        'reference_price_on' => ['date du prix', 'date prix', 'date dernier prix', 'price date'],
        'reference_price_source' => ['origine du prix', 'source du prix', 'price source'],
        'exchange_rates.currency' => ['devise', 'monnaie', 'currency', 'code devise'],
        'rate' => ['taux', 'taux de change', 'cours', 'rate', 'exchange rate'],
        'quote_currency' => ['devise de cotation', 'en', 'contre', 'quote currency', 'to'],
        'valid_from' => ['date', 'a partir du', 'depuis', 'date d effet', 'valid from', 'from'],
    ];

    /** Words a file uses for a status, a category or a kind of document → the value kept. */
    private const WORDS = [
        'status' => ['produced' => 'produced', 'fabrique' => 'produced', 'produit' => 'produced', 'termine' => 'produced', 'delivered' => 'delivered', 'livre' => 'delivered',
            'expedie' => 'delivered', 'shipped' => 'delivered', 'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'annule' => 'cancelled'],
        'category' => ['subcontracting' => 'subcontracting', 'soustraitance' => 'subcontracting', 'externalservice' => 'external_service', 'prestation' => 'external_service',
            'service' => 'external_service', 'purchase' => 'purchase', 'achat' => 'purchase', 'transport' => 'transport', 'labour' => 'labour', 'labor' => 'labour', 'maindoeuvre' => 'labour',
            'mo' => 'labour', 'other' => 'other', 'autre' => 'other', 'divers' => 'other'],
        'kind' => ['invoice' => 'invoice', 'facture' => 'invoice', 'creditnote' => 'credit_note', 'avoir' => 'credit_note'],
        // Where an OF stands, as an ERP or a file says it.
        'of_status' => ['planned' => 'planned', 'prevu' => 'planned', 'planifie' => 'planned', 'enattente' => 'planned', 'attente' => 'planned', 'pretalancer' => 'planned',
            'inprogress' => 'in_progress', 'encours' => 'in_progress', 'lance' => 'in_progress', 'started' => 'in_progress', 'enproduction' => 'in_progress',
            'completed' => 'completed', 'termine' => 'completed', 'fini' => 'completed', 'cloture' => 'completed', 'clos' => 'completed', 'finished' => 'completed', 'done' => 'completed',
            'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'annule' => 'cancelled'],
        // Where a client order stands.
        'order_status' => ['open' => 'open', 'ouverte' => 'open', 'ouvert' => 'open', 'nouvelle' => 'open', 'planned' => 'open', 'prevu' => 'open', 'planifie' => 'open', 'enattente' => 'open',
            'inprogress' => 'in_progress', 'encours' => 'in_progress', 'lance' => 'in_progress', 'enproduction' => 'in_progress',
            'completed' => 'completed', 'termine' => 'completed', 'terminee' => 'completed', 'livre' => 'completed', 'livree' => 'completed', 'soldee' => 'completed', 'cloture' => 'completed',
            'cloturee' => 'completed', 'fini' => 'completed', 'done' => 'completed', 'cancelled' => 'cancelled', 'canceled' => 'cancelled', 'annule' => 'cancelled', 'annulee' => 'cancelled'],
    ];

    /** Words a file uses to say yes or no, for "this weight is an estimate". */
    private const YES_NO = ['oui' => true, 'o' => true, 'yes' => true, 'y' => true, '1' => true, 'x' => true, 'vrai' => true, 'true' => true, 'estime' => true, 'estimee' => true,
        'estimation' => true, 'estimated' => true, 'non' => false, 'n' => false, 'no' => false, '0' => false, 'faux' => false, 'false' => false, 'pese' => false, 'pesee' => false,
        'mesure' => false, 'reel' => false, 'weighed' => false, 'measured' => false];

    /** Units a waste is counted in (never a length). */
    private const LOT_UNITS = ['kg' => 'kg', 'kilo' => 'kg', 'kilos' => 'kg', 'kilogramme' => 'kg', 'kilogrammes' => 'kg', 'kilogram' => 'kg', 'kgs' => 'kg',
        't' => 't', 'tonne' => 't', 'tonnes' => 't', 'ton' => 't', 'tons' => 't', 'l' => 'l', 'litre' => 'l', 'litres' => 'l', 'liter' => 'l', 'liters' => 'l',
        'm3' => 'm3', 'metrecube' => 'm3', 'metrescubes' => 'm3', 'piece' => 'piece', 'pieces' => 'piece', 'pc' => 'piece', 'pcs' => 'piece', 'u' => 'piece', 'unite' => 'piece', 'unites' => 'piece'];

    /** Who imports: the lots are created in their name, and only on the sites where they may create lots. */
    private ?User $actor = null;

    private string $source = 'web';

    /** @var array<int, true> sites that received lots, for their stock limits */
    private array $sitesTouched = [];

    /** @var array<string, Collection<int, object>> sites, zones and types of the company, read once per file */
    private array $cache = [];

    /**
     * Whether a person may import this kind of file: lots for who creates lots somewhere, the rest for who manages production.
     */
    public static function allowed(User $user, string $target): bool
    {
        return in_array($target, self::WASTE_TARGETS, true) ? app(AccessResolver::class)->siteIdsFor($user, 'lots.create') !== [] : $user->can('production.manage');
    }

    /** @return list<int> */
    public function sitesTouched(): array
    {
        return array_keys($this->sitesTouched);
    }

    /** What a raw material is, as files say it. */
    private const NATURES = ['tissu' => 'fabric', 'tissus' => 'fabric', 'fabric' => 'fabric', 'maille' => 'fabric', 'fil' => 'thread', 'fils' => 'thread', 'thread' => 'thread',
        'fourniture' => 'trim', 'fournitures' => 'trim', 'accessoire' => 'trim', 'accessoires' => 'trim', 'trim' => 'trim', 'emballage' => 'packaging', 'emballages' => 'packaging',
        'packaging' => 'packaging', 'chimique' => 'chemical', 'produitchimique' => 'chemical', 'produitschimiques' => 'chemical', 'chemical' => 'chemical', 'autre' => 'other', 'other' => 'other'];

    private const UNITS = ['m' => 'm', 'metre' => 'm', 'metres' => 'm', 'meter' => 'm', 'ml' => 'm', 'mtr' => 'm', 'mtrs' => 'm', 'kg' => 'kg', 'kilo' => 'kg', 'kilogramme' => 'kg', 'kilogram' => 'kg',
        'piece' => 'piece', 'pieces' => 'piece', 'pc' => 'piece', 'pcs' => 'piece', 'u' => 'piece', 'unite' => 'piece', 'unit' => 'piece',
        'm2' => 'm2', 'metrecarre' => 'm2', 'metrescarres' => 'm2', 'squaremeter' => 'm2', 'squaremeters' => 'm2', 'squaremetre' => 'm2', 'sqm' => 'm2',
        'ft2' => 'ft2', 'piedcarre' => 'ft2', 'piedscarres' => 'ft2', 'squarefeet' => 'ft2', 'squarefoot' => 'ft2', 'sqft' => 'ft2',
        'in2' => 'in2', 'poucecarre' => 'in2', 'poucescarres' => 'in2', 'squareinch' => 'in2', 'squareinches' => 'in2', 'sqin' => 'in2',
        'cm2' => 'cm2', 'centimetrecarre' => 'cm2', 'centimetrescarres' => 'cm2', 'squarecentimeter' => 'cm2', 'squarecentimetre' => 'cm2',
        'l' => 'l', 'litre' => 'l', 'litres' => 'l', 'liter' => 'l', 'liters' => 'l', 'lt' => 'l'];

    /**
     * The first sheet of the file: its headings and its lines.
     *
     * @return array{headers: list<string>, rows: list<list<mixed>>}
     */
    public function read(UploadedFile $file): array
    {
        // Read with the spreadsheet library itself: values come raw (a date is a day count, a number a number).
        $type = match (strtolower($file->getClientOriginalExtension())) {
            'xlsx' => 'Xlsx', 'xls' => 'Xls', default => 'Csv',
        };
        $reader = IOFactory::createReader($type);
        if ($reader instanceof Csv) {
            // The separator (comma, semicolon, tab) is inferred; the encoding of old exports is often not UTF-8.
            $reader->setInputEncoding(Csv::guessEncoding($file->getRealPath(), 'CP1252'));
        }
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($file->getRealPath())->getSheet(0)->toArray(null, true, false, false);
        $sheet = array_values(array_filter($sheet, fn (array $row) => array_filter($row, fn ($cell) => $cell !== null && trim((string) $cell) !== '') !== []));
        if (count($sheet) < 2) {
            throw new RuntimeException('EMPTY');
        }

        return ['headers' => array_map(fn ($cell) => trim((string) $cell), array_shift($sheet)), 'rows' => array_map('array_values', $sheet)];
    }

    /**
     * Where each piece of information probably is: the column whose heading looks like the name of the field, in
     * French or in English.
     *
     * @param  list<string>  $headers
     * @return array<string, int|null>
     */
    public function suggest(string $target, array $headers): array
    {
        $normalized = array_map(self::normalize(...), $headers);
        $mapping = [];
        $taken = [];
        foreach (array_keys(self::TARGETS[$target]) as $field) {
            // The name of the field as the screens show it, in both languages, then the usual headings of an export.
            $names = array_map(self::normalize(...), [$field, (string) trans("imports.fields.{$target}.{$field}", [], 'fr'), (string) trans("imports.fields.{$target}.{$field}", [], 'en'), ...(self::ALIASES["{$target}.{$field}"] ?? self::ALIASES[$field] ?? [])]);
            // The most specific name wins: names are tried in order, each against the headings not yet used.
            $found = null;
            foreach ($names as $name) {
                $index = array_search($name, array_diff_key($normalized, array_flip($taken)), true);
                if ($name !== '' && $index !== false) {
                    $found = (int) $index;
                    break;
                }
            }
            $mapping[$field] = $found;
            if ($found !== null) {
                $taken[] = $found;
            }
        }

        return $mapping;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @param  array<string, int|null>  $mapping  field => column
     * @return array{total: int, created: int, updated: int, unchanged: int, also_created: array<string, int>, errors: list<array{line: int, message: string}>}
     */
    public function run(string $target, array $rows, array $mapping, bool $dryRun, ?User $actor = null, string $source = 'web'): array
    {
        $fields = self::TARGETS[$target];
        $user = $actor ?? auth()->user();
        $this->actor = $user instanceof User ? $user : null;
        $this->source = $source;
        $this->sitesTouched = [];
        $this->cache = [];
        $result = ['total' => count($rows), 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'also_created' => [], 'errors' => []];

        // Batches, prices and consumptions cost waste lots again: once per material and OF when the import is written, not
        // once a line, and not at all for a dry run.
        LotCost::deferred(function () use ($rows, $fields, $mapping, $target, $dryRun, &$result) {
            DB::beginTransaction();
            try {
                foreach ($rows as $index => $row) {
                    $line = $index + 2; // the heading is line 1
                    try {
                        $values = [];
                        foreach ($fields as $field => [$type, $required]) {
                            $column = $mapping[$field] ?? null;
                            $values[$field] = $column === null ? null : $this->parse($row[$column] ?? null, $type, $field);
                            if ($required && $values[$field] === null) {
                                throw new RuntimeException(__('imports.errors.required', ['field' => __("imports.fields.{$target}.{$field}")]));
                            }
                        }
                        // One line fails alone: what it wrote before failing is undone, the others go on.
                        DB::transaction(function () use ($target, $values, &$result) {
                            // Counted only once the line has gone through: a line that fails created nothing.
                            $also = $result['also_created'];
                            $outcome = $this->{'import'.Str::studly($target)}($values, $also);
                            $result[$outcome]++;
                            $result['also_created'] = $also;
                        });
                    } catch (Throwable $error) {
                        $known = $error instanceof RuntimeException && ! $error instanceof \PDOException;
                        $result['errors'][] = ['line' => $line, 'message' => $known ? $error->getMessage() : __('imports.errors.unexpected')];
                        if (! $known) {
                            report($error);
                        }
                    }
                }
                $dryRun ? DB::rollBack() : DB::commit();
            } catch (Throwable $error) {
                DB::rollBack();
                throw $error;
            }
        }, flush: ! $dryRun);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importClients(array $v, array &$also): string
    {
        return $this->upsert(ProductionClient::class, ['code' => $v['code'] ?? $this->codeFrom($v['name'])], array_filter($v, fn ($value) => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importSuppliers(array $v, array &$also): string
    {
        return $this->upsert(ProductionSupplier::class, ['code' => $v['code'] ?? $this->codeFrom($v['name'])], array_filter($v, fn ($value) => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importMaterials(array $v, array &$also): string
    {
        $unit = $v['unit'] === null ? null : (self::UNITS[self::normalize($v['unit'])] ?? throw new RuntimeException(__('imports.errors.unit', ['value' => $v['unit']])));
        $existing = RawMaterial::query()->where('reference', $v['reference'])->first();
        // A grammage the file only estimates (from the kind of fabric) never replaces one given; a given one replaces it.
        $estimated = $v['grammage_estimated'] === null ? false
            : (self::YES_NO[self::normalize($v['grammage_estimated'])] ?? throw new RuntimeException(__('imports.errors.yes_no', ['field' => __('imports.fields.materials.grammage_estimated'), 'value' => $v['grammage_estimated']])));
        if ($estimated && $existing?->grammage_gsm !== null && ! $existing->grammage_estimated) {
            $v['grammage_gsm'] = null;
        }
        $outcome = $this->upsert(RawMaterial::class, ['reference' => $v['reference']], array_filter([
            'name' => $v['name'] ?? ($existing === null ? $v['reference'] : null),
            'production_supplier_id' => $v['supplier'] === null ? null : $this->party(ProductionSupplier::class, $v['supplier'], 'suppliers', $also),
            'unit_id' => $unit === null && $existing !== null ? null : DB::table('units')->where('code', $unit ?? 'm')->value('id'),
            'color_label' => $v['color_label'], 'grammage_gsm' => $v['grammage_gsm'], 'grammage_estimated' => $v['grammage_gsm'] === null ? null : $estimated,
            'width_cm' => $v['width_cm'], 'category' => $v['category'],
            'kind' => $v['nature'] === null ? null : (self::NATURES[self::normalize($v['nature'])] ?? throw new RuntimeException(__('imports.errors.nature', ['value' => $v['nature']]))),
            'unit_weight_kg' => $v['unit_weight_kg'],
            'supplied_by_client' => $v['supplied_by_client'] === null ? null
                : (self::YES_NO[self::normalize($v['supplied_by_client'])] ?? throw new RuntimeException(__('imports.errors.yes_no', ['field' => __('imports.fields.materials.supplied_by_client'), 'value' => $v['supplied_by_client']]))),
        ], fn ($value) => $value !== null)
            // The reference price a person typed in DivaWaste stays theirs.
            + ($v['reference_price'] === null || $existing?->getAttribute('reference_price_source') === 'entered' ? [] : [
                'reference_price' => $v['reference_price'], 'reference_price_currency' => $this->currency($v['reference_price_currency']) ?? $this->companyCurrency(),
                'reference_price_on' => $v['reference_price_on'],
                'reference_price_source' => in_array($v['reference_price_source'], ['invoice', 'order', 'supplier'], true) ? $v['reference_price_source'] : 'import',
            ]));
        // A type of waste of the company, by its code or its name, never created from a file: the material leaves it all.
        if ($v['waste_type'] !== null) {
            $type = (int) (WasteType::query()->where('code', $v['waste_type'])->orWhere('name', $v['waste_type'])->value('id')
                ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.materials.waste_type'), 'value' => $v['waste_type']])));
            $material = RawMaterial::query()->where('reference', $v['reference'])->firstOrFail();
            $cutting = app(CuttingWaste::class);
            $current = $cutting->shares([(int) $material->id])[(int) $material->id];
            $line = RawMaterial::defaultWasteLine($type, $material->getAttribute('kind'), DB::table('units')->where('id', $material->getAttribute('unit_id'))->value('code') === 'm');
            // The same type already said, with whatever calculation: left as it is.
            if (count($current) !== 1 || $current[0]['type'] !== $type) {
                $cutting->save((int) $material->getAttribute('company_id'), (int) $material->id, [$line]);
                $outcome = $outcome === 'unchanged' ? 'updated' : $outcome;
            }
        }

        if ($v['batch_number'] !== null) {
            $material = RawMaterial::query()->where('reference', $v['reference'])->firstOrFail();
            $batch = array_filter(['received_on' => $v['received_on'], 'quantity' => $v['batch_quantity']], fn ($value) => $value !== null);
            $changed = $this->sync('raw_material_batches', ['raw_material_id' => $material->id, 'batch_number' => $v['batch_number']], $batch,
                // A new lot is delivered, unless said otherwise, by the supplier of its material; an existing lot keeps its own.
                ['company_id' => $material->company_id, 'ulid' => strtoupper((string) Str::ulid()), 'production_supplier_id' => $material->production_supplier_id, 'import_source' => 'import']);
            if ($changed) {
                // Written without the batch model (and its hook): the lots of the material are costed again here.
                LotCost::refreshMaterials([(int) $material->id]);
            }
            $outcome = $outcome === 'unchanged' && $changed ? 'updated' : $outcome;
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importArticles(array $v, array &$also): string
    {
        $existing = Article::query()->where('reference', $v['reference'])->first();
        $outcome = $this->upsert(Article::class, ['reference' => $v['reference']], array_filter([
            'name' => $v['name'] ?? ($existing === null ? $v['reference'] : null), 'family' => $v['family'],
            'production_client_id' => $v['client'] === null ? null : $this->party(ProductionClient::class, $v['client'], 'clients', $also),
        ], fn ($value) => $value !== null));

        // A line may also say what one piece consumes; several lines of the same article list several materials.
        if ($v['material'] !== null) {
            if ($v['quantity_per_piece'] === null) {
                throw new RuntimeException(__('imports.errors.required', ['field' => __('imports.fields.articles.quantity_per_piece')]));
            }
            $article = Article::query()->where('reference', $v['reference'])->firstOrFail();
            $materialId = RawMaterial::query()->where('reference', $v['material'])->value('id') ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.articles.material'), 'value' => $v['material']]));
            $changed = $this->sync('article_materials', ['article_id' => $article->id, 'raw_material_id' => $materialId],
                ['quantity_per_piece' => $v['quantity_per_piece']], ['company_id' => $article->company_id]);
            $outcome = $outcome === 'unchanged' && $changed ? 'updated' : $outcome;
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importOrders(array $v, array &$also): string
    {
        $clientId = $this->party(ProductionClient::class, $v['client'], 'clients', $also);
        $outcome = $this->upsert(CustomerOrder::class, ['order_number' => $v['order_number']], array_filter([
            'production_client_id' => $clientId, 'ordered_on' => $v['ordered_on'], 'due_on' => $v['due_on'],
            'status' => $v['status'] === null ? null : $this->word('order_status', $v['status'], 'orders.status'),
            // Its prices are in this currency (the ERP's invoices in euros, say); none said: the company's.
            'currency_code' => $this->currency($v['currency']),
        ], fn ($value) => $value !== null));
        $order = CustomerOrder::query()->where('order_number', $v['order_number'])->firstOrFail();
        $articleId = $this->article($v['article'], $clientId, $also);

        $changed = $this->sync('customer_order_lines', ['customer_order_id' => $order->id, 'article_id' => $articleId], array_filter(['quantity' => $v['quantity'], 'unit_price' => $v['unit_price']], fn ($value) => $value !== null), ['company_id' => $order->getAttribute('company_id')]);

        return $outcome === 'unchanged' && $changed ? 'updated' : $outcome;
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importManufacturingOrders(array $v, array &$also): string
    {
        $order = $v['customer_order'] === null ? null : CustomerOrder::query()->where('order_number', $v['customer_order'])->first();
        $clientId = $order !== null ? (int) $order->getAttribute('production_client_id') : ($v['client'] === null ? null : $this->party(ProductionClient::class, $v['client'], 'clients', $also));
        if ($v['customer_order'] !== null && $order === null) {
            // The order is not known yet: it is created with the client named on the line.
            $clientId ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.manufacturing_orders.customer_order'), 'value' => $v['customer_order']]));
            $order = CustomerOrder::query()->create(['order_number' => $v['customer_order'], 'production_client_id' => $clientId, 'status' => 'open']);
            $also['orders'] = ($also['orders'] ?? 0) + 1;
        }
        $articleId = $this->article($v['article'], $clientId, $also);
        if ($order !== null) {
            DB::table('customer_order_lines')->insertOrIgnore(['company_id' => $order->getAttribute('company_id'), 'customer_order_id' => $order->id, 'article_id' => $articleId,
                'quantity' => $v['quantity_planned'], 'created_at' => now(), 'updated_at' => now()]);
        }

        $existing = ProductionOrder::query()->where('order_number', $v['order_number'])->first();
        $outcome = $this->upsert(ProductionOrder::class, ['order_number' => $v['order_number']], array_filter([
            'article_id' => $articleId, 'customer_order_id' => $order?->id, 'quantity_planned' => $v['quantity_planned'], 'quantity_produced' => $v['quantity_produced'],
            'started_on' => $v['started_on'], 'finished_on' => $v['finished_on'],
            // The status the file says; without one, the dates say where the OF stands.
            'status' => $v['status'] !== null ? $this->word('of_status', $v['status'], 'manufacturing_orders.status')
                : ($v['finished_on'] !== null ? 'completed' : ($v['started_on'] !== null ? 'in_progress' : ($existing === null ? 'planned' : null))),
        ], fn ($value) => $value !== null));
        $of = ProductionOrder::query()->where('order_number', $v['order_number'])->firstOrFail();
        $companyId = (int) $of->getAttribute('company_id');
        $touched = false;

        // A stage of the OF on a site: several lines of the same OF describe its route through the workshops.
        if ($v['step'] !== null) {
            $stepId = ProductionData::steps($companyId)->get(['id', 'code', 'name'])
                ->first(fn ($step) => in_array(self::normalize($v['step']), array_map(self::normalize(...), [$step->code, ...array_values((array) json_decode((string) $step->name, true))]), true))
                ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.manufacturing_orders.step'), 'value' => $v['step']]));
            $stepId = (int) $stepId->id;
            $siteId = $v['site'] === null ? null : DB::table('sites')->where('company_id', $companyId)->where(fn ($query) => $query->where('code', $v['site'])->orWhere('name', $v['site']))->value('id');
            $siteId ??= throw new RuntimeException($v['site'] === null ? __('imports.errors.required', ['field' => __('imports.fields.manufacturing_orders.site')])
                : __('imports.errors.unknown', ['what' => __('imports.fields.manufacturing_orders.site'), 'value' => $v['site']]));
            $sequence = DB::table('production_order_steps')->where('production_order_id', $of->id)->where('production_step_id', $stepId)->value('sequence')
                ?? ((int) DB::table('production_order_steps')->where('production_order_id', $of->id)->max('sequence') + 1);
            $touched = $this->sync('production_order_steps', ['production_order_id' => $of->id, 'production_step_id' => $stepId],
                array_filter(['site_id' => $siteId, 'pieces_done' => $v['pieces_done']], fn ($value) => $value !== null), ['company_id' => $companyId, 'sequence' => $sequence]);
        }

        // What the OF consumed of a material: the quantity on the line replaces the one already known for it.
        if ($v['material'] !== null) {
            $materialId = RawMaterial::query()->where('reference', $v['material'])->value('id') ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.manufacturing_orders.material'), 'value' => $v['material']]));
            $quantity = $v['consumed_quantity'] ?? throw new RuntimeException(__('imports.errors.required', ['field' => __('imports.fields.manufacturing_orders.consumed_quantity')]));
            $batchId = $v['batch_number'] === null ? null : (DB::table('raw_material_batches')->where('raw_material_id', $materialId)->where('batch_number', $v['batch_number'])->value('id')
                ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __('imports.fields.manufacturing_orders.batch_number'), 'value' => $v['batch_number']])));
            if ($this->sync('production_order_consumptions', ['production_order_id' => $of->id, 'raw_material_id' => $materialId, 'raw_material_batch_id' => $batchId],
                ['quantity' => $quantity], ['company_id' => $companyId])) {
                // Its lots without a batch of their own are priced by the batch it consumed.
                LotCost::refreshOrders([(int) $of->id]);
                $touched = true;
            }
        }

        return $outcome === 'unchanged' && $touched ? 'updated' : $outcome;
    }

    /**
     * The pieces of one size of an OF: added to its size run, or changed there. A size the company does not have yet
     * joins its sizes, after the others; an OF that follows a grid takes only the sizes of its grid. As on the OF's page,
     * its planned quantity becomes the total of its sizes.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importOfSizes(array $v, array &$also): string
    {
        $of = $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'of_sizes.manufacturing_order');
        $grid = $of->getAttribute('size_grid_id') === null ? null : SizeGrid::query()->find($of->getAttribute('size_grid_id'));
        $typed = mb_substr(trim($v['size']), 0, 20);
        $code = $grid !== null ? collect($grid->sizes)->first(fn (string $size) => mb_strtolower($size) === mb_strtolower($typed))
            : Size::query()->get(['code'])->pluck('code')->first(fn (string $size) => mb_strtolower($size) === mb_strtolower($typed));
        if ($code === null && $grid !== null) {
            throw new RuntimeException(__('imports.errors.size_not_in_grid', ['size' => $typed, 'grid' => $grid->name]));
        }
        if ($code === null) {
            Size::query()->create(['code' => $typed, 'position' => (int) Size::query()->max('position') + 10]);
            $also['sizes'] = ($also['sizes'] ?? 0) + 1;
            $code = $typed;
        }
        $lines = collect($of->getAttribute('size_quantities') ?? []);
        $current = $lines->first(fn (array $line) => $line['size'] === $code);
        if ($current !== null && (int) $current['quantity'] === (int) $v['quantity']) {
            return 'unchanged';
        }
        $lines = $current === null ? $lines->push(['size' => $code, 'quantity' => (int) $v['quantity']])
            : $lines->map(fn (array $line) => $line['size'] === $code ? ['size' => $code, 'quantity' => (int) $v['quantity']] : $line);
        // In the order of the grid, or of the company's sizes.
        $order = array_flip($grid !== null ? $grid->sizes : Size::query()->orderBy('position')->orderBy('id')->pluck('code')->all());
        $lines = $lines->sortBy(fn (array $line) => $order[$line['size']] ?? PHP_INT_MAX)->values()->all();
        $total = array_sum(array_column($lines, 'quantity'));
        $of->forceFill(['size_quantities' => $lines] + ($total > 0 ? ['quantity_planned' => $total] : []))->save();

        return $current === null ? 'created' : 'updated';
    }

    /**
     * A spread (matelas) of an OF, as the cutting room laid it: a fabric counted in metres, the length of a layer, its
     * layers planned and done, the laize and grammage of the rolls when they differ from the fabric's. The efficiency of
     * its placement, unless the line says it, is the company's usual one, as for a spread typed on the OF. Read again,
     * a spread with the same external reference is that spread, updated, not a second one.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importSpreads(array $v, array &$also): string
    {
        $of = $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'spreads.manufacturing_order');
        $material = $this->known(RawMaterial::class, 'reference', $v['material'], 'spreads.material');
        if (DB::table('units')->where('id', $material->getAttribute('unit_id'))->value('code') !== 'm') {
            throw new RuntimeException(__('imports.errors.spread_fabric', ['material' => $v['material']]));
        }
        if (bccomp((string) $v['length_m'], '0', 3) <= 0 || bccomp((string) $v['length_m'], '100', 3) > 0 || (int) $v['layers_planned'] < 1) {
            throw new RuntimeException(__('imports.errors.spread_size'));
        }
        $existing = $v['external_reference'] === null ? null : CuttingSpread::query()->where('external_reference', $v['external_reference'])->first();
        if ($existing !== null && (int) $existing->getAttribute('production_order_id') !== (int) $of->id) {
            throw new RuntimeException(__('imports.errors.spread_of_other_order', ['spread' => $v['external_reference']]));
        }
        // A laize or a grammage equal to the fabric's is not the spread's own: it follows the fabric.
        $own = fn (string $key) => $v[$key] === null || ($material->getAttribute($key) !== null && bccomp((string) $v[$key], (string) $material->getAttribute($key), 2) === 0) ? null : $v[$key];
        $efficiency = $v['efficiency_pct'] ?? $existing?->getAttribute('efficiency_pct') ?? app(CuttingWaste::class)->defaultEfficiency();
        $attributes = ['production_order_id' => $of->id, 'raw_material_id' => $material->id, 'length_m' => $v['length_m'], 'efficiency_pct' => $efficiency,
            'width_cm' => $own('width_cm'), 'grammage_gsm' => $own('grammage_gsm'), 'layers_planned' => (int) $v['layers_planned'],
            'layers_done' => $v['layers_done'] === null ? null : (int) $v['layers_done'],
            // Cut the day it says, or — its layers done — the day it is imported.
            'cut_on' => $v['cut_on'] ?? ($v['layers_done'] === null ? null : ($existing?->getAttribute('cut_on')?->toDateString() ?? now()->toDateString())), 'notes' => $v['notes']];
        if ($existing === null) {
            CuttingSpread::query()->create($attributes + ['external_reference' => $v['external_reference']]);

            return 'created';
        }
        $existing->fill($attributes);
        // Figures read back as "2.350" are the same as "2.35": only a real difference is a change.
        $changed = collect($existing->getDirty())->reject(fn ($value, string $key) => is_numeric($value) && is_numeric($existing->getOriginal($key))
            && bccomp((string) $value, (string) $existing->getOriginal($key), 3) === 0);
        if ($changed->isEmpty()) {
            return 'unchanged';
        }
        $existing->save();

        return 'updated';
    }

    /**
     * A delivery of a material: its supplier, its quantity and what it cost. The material must exist.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importReceivedLots(array $v, array &$also): string
    {
        $material = $this->known(RawMaterial::class, 'reference', $v['material'], 'received_lots.material');
        $existing = RawMaterialBatch::query()->where('raw_material_id', $material->id)->where('batch_number', $v['batch_number'])->first();
        $quantity = $v['batch_quantity'] ?? ($existing?->getAttribute('quantity') === null ? null : (string) $existing->getAttribute('quantity'));
        $amounts = ProductionFinance::reconcile($quantity, $v['unit_price'], $v['total_amount']) ?? throw new RuntimeException(__('imports.errors.amount_mismatch'));
        $priced = $amounts['unit_price'] !== null || $amounts['total_amount'] !== null || $v['delivery_cost'] !== null;

        return $this->upsert(RawMaterialBatch::class, ['raw_material_id' => $material->id, 'batch_number' => $v['batch_number']], array_filter([
            // Named on the line, or — for a new lot only — the supplier the material proposes.
            'production_supplier_id' => $v['supplier'] !== null ? $this->party(ProductionSupplier::class, $v['supplier'], 'suppliers', $also) : ($existing === null ? $material->getAttribute('production_supplier_id') : null),
            'supplier_batch_reference' => $v['supplier_batch_reference'], 'received_on' => $v['received_on'], 'quantity' => $v['batch_quantity'],
            'unit_price' => $v['unit_price'] === null && $v['total_amount'] === null ? null : $amounts['unit_price'],
            'total_amount' => $v['unit_price'] === null && $v['total_amount'] === null ? null : $amounts['total_amount'],
            'delivery_cost' => $v['delivery_cost'],
            'currency_code' => $priced ? ($this->currency($v['currency']) ?? ($existing?->getAttribute('currency_code') === null ? $this->companyCurrency() : null)) : null,
            'delivery_note' => $v['delivery_note'], 'invoice_reference' => $v['invoice_reference'], 'external_reference' => $v['external_reference'],
            'import_source' => $existing === null ? 'import' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * What an OF took of a material, from which received lot. One line per OF, material, lot and stage; a line without
     * a lot stays "lot non précisé".
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importConsumptions(array $v, array &$also): string
    {
        $of = $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'consumptions.manufacturing_order');
        $material = $this->known(RawMaterial::class, 'reference', $v['material'], 'consumptions.material');
        $batchId = $v['batch_number'] === null ? null : (RawMaterialBatch::query()->where('raw_material_id', $material->id)->where('batch_number', $v['batch_number'])->value('id')
            ?? throw new RuntimeException(__('imports.errors.unknown_lot', ['lot' => $v['batch_number'], 'material' => $v['material']])));
        $companyId = (int) $of->getAttribute('company_id');
        $stepId = $v['step'] === null ? null : $this->step($companyId, $v['step'], 'consumptions.step');
        $exists = DB::table('production_order_consumptions')->where('production_order_id', $of->id)->where('raw_material_id', $material->id)
            ->where(fn ($query) => $batchId === null ? $query->whereNull('raw_material_batch_id') : $query->where('raw_material_batch_id', $batchId))
            ->where(fn ($query) => $stepId === null ? $query->whereNull('production_step_id') : $query->where('production_step_id', $stepId))->exists();
        // Nothing left without a lot (all of it now named by its lots): the line "lot non précisé" goes, it would count twice.
        if ($batchId === null && bccomp((string) $v['consumed_quantity'], '0', 3) === 0 && bccomp((string) ($v['delivered_quantity'] ?? '0'), '0', 3) === 0) {
            if (! $exists) {
                return 'unchanged';
            }
            DB::table('production_order_consumptions')->where('production_order_id', $of->id)->where('raw_material_id', $material->id)->whereNull('raw_material_batch_id')
                ->where(fn ($query) => $stepId === null ? $query->whereNull('production_step_id') : $query->where('production_step_id', $stepId))->delete();
            LotCost::refreshOrders([(int) $of->id]);

            return 'updated';
        }
        $changed = $this->sync('production_order_consumptions', ['production_order_id' => $of->id, 'raw_material_id' => $material->id, 'raw_material_batch_id' => $batchId, 'production_step_id' => $stepId],
            array_filter(['quantity' => $v['consumed_quantity'], 'delivered_quantity' => $v['delivered_quantity'],
                'site_id' => $v['site'] === null ? null : $this->site($companyId, $v['site'], 'consumptions.site'), 'consumed_on' => $v['consumed_on']],
                fn ($value) => $value !== null), ['company_id' => $companyId]);
        if ($changed) {
            LotCost::refreshOrders([(int) $of->id]);
        }

        return ! $exists ? 'created' : ($changed ? 'updated' : 'unchanged');
    }

    /**
     * Finished goods made by an OF. The client and the order are those of the OF: the line cannot say others.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importProducedLots(array $v, array &$also): string
    {
        $of = $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'produced_lots.manufacturing_order');
        $companyId = (int) $of->getAttribute('company_id');
        $existing = ProducedLot::query()->where('lot_number', $v['lot_number'])->first();
        if ($existing !== null && (int) $existing->getAttribute('production_order_id') !== (int) $of->id) {
            throw new RuntimeException(__('imports.errors.lot_of_other_order', ['lot' => $v['lot_number']]));
        }
        $status = $v['status'] === null ? ($v['delivered_on'] !== null ? 'delivered' : null) : $this->word('status', $v['status'], 'produced_lots.status');
        $outcome = $this->upsert(ProducedLot::class, ['lot_number' => $v['lot_number']], array_filter([
            'production_order_id' => $of->id, 'quantity' => $v['quantity'], 'produced_on' => $v['produced_on'], 'status' => $status, 'delivered_on' => $v['delivered_on'],
            'production_step_id' => $v['step'] === null ? null : $this->step($companyId, $v['step'], 'produced_lots.step'),
            'site_id' => $v['site'] === null ? null : $this->site($companyId, $v['site'], 'produced_lots.site'),
            'external_reference' => $v['external_reference'], 'unit_id' => $existing === null ? DB::table('units')->where('code', 'piece')->value('id') : null,
            'import_source' => $existing === null ? 'import' : null,
        ], fn ($value) => $value !== null));
        // The pieces made by the OF are the sum of its lots.
        $of->forceFill(['quantity_produced' => (int) DB::table('produced_lots')->where('production_order_id', $of->id)->where('status', '!=', 'cancelled')->sum('quantity')])->save();

        return $outcome;
    }

    /**
     * A cost of an OF beside its materials. The document reference identifies it: the same reference on the same OF is
     * the same expense, so a file imported twice does not count it twice.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importExpenses(array $v, array &$also): string
    {
        $of = $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'expenses.manufacturing_order');
        $existing = ProductionOrderExpense::query()->where('production_order_id', $of->id)->where('reference', $v['reference'])->first();

        return $this->upsert(ProductionOrderExpense::class, ['production_order_id' => $of->id, 'reference' => $v['reference']], array_filter([
            'description' => $v['description'], 'amount' => $v['amount'], 'incurred_on' => $v['incurred_on'],
            'category' => $v['category'] === null ? ($existing === null ? 'other' : null) : $this->word('category', $v['category'], 'expenses.category'),
            'production_supplier_id' => $v['supplier'] === null ? null : $this->party(ProductionSupplier::class, $v['supplier'], 'suppliers', $also),
            'currency_code' => $this->currency($v['currency']) ?? ($existing === null ? $this->companyCurrency() : null), 'import_source' => $existing === null ? 'import' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * An invoice or a credit note issued for an order, optionally for one of its OFs.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importInvoices(array $v, array &$also): string
    {
        $order = $this->known(CustomerOrder::class, 'order_number', $v['customer_order'], 'invoices.customer_order');
        $of = $v['manufacturing_order'] === null ? null : $this->known(ProductionOrder::class, 'order_number', $v['manufacturing_order'], 'invoices.manufacturing_order');
        if ($of !== null && (int) $of->getAttribute('customer_order_id') !== (int) $order->id) {
            throw new RuntimeException(__('imports.errors.order_of_other', ['of' => $v['manufacturing_order'], 'order' => $v['customer_order']]));
        }
        $existing = CustomerOrderInvoice::query()->where('number', $v['number'])->first();
        if ($existing !== null && (int) $existing->getAttribute('customer_order_id') !== (int) $order->id) {
            throw new RuntimeException(__('imports.errors.invoice_of_other_order', ['number' => $v['number']]));
        }

        return $this->upsert(CustomerOrderInvoice::class, ['number' => $v['number']], array_filter([
            'customer_order_id' => $order->id, 'production_order_id' => $of?->id, 'amount' => $v['amount'], 'issued_on' => $v['issued_on'],
            'kind' => $v['kind'] === null ? ($existing === null ? 'invoice' : null) : $this->word('kind', $v['kind'], 'invoices.kind'),
            'currency_code' => $this->currency($v['currency']) ?? ($existing === null ? ($order->getAttribute('currency_code') ?? $this->companyCurrency()) : null),
            'import_source' => $existing === null ? 'import' : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * A record the line depends on: it must already exist. Nothing is created in its place.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    private function known(string $model, string $column, string $value, string $field): Model
    {
        return $model::query()->where($column, $value)->first() ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __("imports.fields.{$field}"), 'value' => $value]));
    }

    private function step(int $companyId, string $value, string $field): int
    {
        $step = ProductionData::steps($companyId)->get(['id', 'code', 'name'])
            ->first(fn ($step) => in_array(self::normalize($value), array_map(self::normalize(...), [$step->code, ...array_values((array) json_decode((string) $step->name, true))]), true))
            ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __("imports.fields.{$field}"), 'value' => $value]));

        return (int) $step->id;
    }

    private function site(int $companyId, string $value, string $field): int
    {
        return (int) (DB::table('sites')->where('company_id', $companyId)->where(fn ($query) => $query->where('code', $value)->orWhere('name', $value))->value('id')
            ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __("imports.fields.{$field}"), 'value' => $value])));
    }

    private function word(string $kind, string $value, string $field): string
    {
        return self::WORDS[$kind][self::normalize($value)] ?? throw new RuntimeException(__('imports.errors.unknown', ['what' => __("imports.fields.{$field}"), 'value' => $value]));
    }

    /**
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importExchangeRates(array $v, array &$also): string
    {
        $base = $this->currency($v['currency']);
        $quote = $this->currency($v['quote_currency']) ?? $this->companyCurrency();
        if ($base === $quote || bccomp((string) $v['rate'], '0', 8) <= 0) {
            throw new RuntimeException(__('imports.errors.rate'));
        }
        $key = ['base_currency_code' => $base, 'quote_currency_code' => $quote, 'valid_from' => $v['valid_from'] ?? now()->toDateString()];
        // A rate typed in DivaWaste for the same day stays the one kept.
        if (ExchangeRate::query()->where($key)->where('source', 'manual')->exists()) {
            return 'unchanged';
        }

        return $this->upsert(ExchangeRate::class, $key, ['rate' => $v['rate'], 'source' => 'import', 'import_source' => $this->source]);
    }

    private function currency(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return DB::table('currencies')->where('code', Str::upper(trim($value)))->value('code') ?? throw new RuntimeException(__('imports.errors.currency', ['value' => $value]));
    }

    private function companyCurrency(): string
    {
        return (string) DB::table('companies')->where('id', app(TenantContext::class)->companyId())->value('currency_code');
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $attributes
     */
    private function upsert(string $model, array $key, array $attributes): string
    {
        $record = $model::query()->where($key)->first();
        if ($record === null) {
            $model::query()->create($key + $attributes);

            return 'created';
        }
        $record->fill($attributes);
        if (! $record->isDirty()) {
            return 'unchanged';
        }
        $record->save();

        return 'updated';
    }

    /**
     * A detail line (no model): inserted, or updated only when a value really differs. Says whether it wrote anything.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $onCreate
     */
    private function sync(string $table, array $key, array $values, array $onCreate): bool
    {
        $query = DB::table($table);
        foreach ($key as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
        $row = (array) ($query->first() ?? []);
        if ($row === []) {
            DB::table($table)->insert($key + $values + $onCreate + ['created_at' => now(), 'updated_at' => now()]);

            return true;
        }
        $changes = array_filter($values, fn ($value, string $column) => is_numeric($value) && is_numeric($row[$column] ?? null)
            ? bccomp((string) $value, (string) $row[$column], 6) !== 0 : (string) $value !== (string) ($row[$column] ?? ''), ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            return false;
        }
        DB::table($table)->where('id', $row['id'])->update($changes + ['updated_at' => now()]);

        return true;
    }

    /**
     * A client or a supplier named by its code or its name; created when it is not known. A name written another way
     * ("PRINTING +" for "PRINTING+") gives the same code: it is that one, not a second one refused for its code.
     *
     * @param  class-string<ProductionClient|ProductionSupplier>  $model
     * @param  array<string, int>  $also
     */
    private function party(string $model, string $value, string $kind, array &$also): int
    {
        $code = $this->codeFrom($value);
        $id = $model::query()->where('code', $value)->orWhere('name', $value)->value('id')
            ?? $model::query()->where('code', $code)->value('id');
        if ($id === null) {
            $id = $model::query()->create(['code' => $code, 'name' => $value])->getKey();
            $also[$kind] = ($also[$kind] ?? 0) + 1;
        }

        return (int) $id;
    }

    /**
     * @param  array<string, int>  $also
     */
    private function article(string $reference, ?int $clientId, array &$also): int
    {
        $id = Article::query()->where('reference', $reference)->value('id');
        if ($id === null) {
            $id = Article::query()->create(['reference' => $reference, 'name' => $reference, 'production_client_id' => $clientId])->getKey();
            $also['articles'] = ($also['articles'] ?? 0) + 1;
        }

        return (int) $id;
    }

    /**
     * A waste lot, created exactly as the lot form creates it (same rules, number, QR label and history), on a site
     * where the person may create lots. A line whose reference was already imported is left as it is, so the same
     * export read twice creates nothing the second time; a line without a reference is a new lot each time.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, int>  $also
     */
    private function importWasteLots(array $v, array &$also): string
    {
        $actor = $this->actor ?? throw new RuntimeException(__('imports.errors.unexpected'));
        if ($v['external_reference'] !== null && ($imported = WasteLot::query()->where('extra_attributes->import_reference', $v['external_reference'])->first()) !== null) {
            return $this->weighImported($imported, $v);
        }
        $unknown = fn (string $field, string $value) => new RuntimeException(__('imports.errors.unknown', ['what' => __("imports.fields.waste_lots.{$field}"), 'value' => $value]));

        $site = $this->named($this->once('sites', fn () => Site::query()->where('is_active', true)->orderBy('id')->get(['id', 'ulid', 'code', 'name'])), $v['site'], ['code', 'name'])
            ?? throw $unknown('site', $v['site']);
        if (! $actor->can('lots.create', (int) $site->id)) {
            throw new RuntimeException(__('imports.errors.site_rights', ['site' => $site->name]));
        }
        $zones = $this->once("zones.{$site->id}", fn () => Zone::query()->where('site_id', $site->id)->where('is_active', true)->orderBy('id')->get(['id', 'ulid', 'code', 'name', 'is_waste_storage']));
        // Without a zone, the lot goes where the site keeps its waste: its storage area, or its only zone.
        $zone = $v['zone'] !== null ? ($this->named($zones, $v['zone'], ['code', 'name']) ?? throw $unknown('zone', $v['zone']))
            : ($zones->firstWhere('is_waste_storage', true) ?? ($zones->count() === 1 ? $zones->first() : throw new RuntimeException(__('imports.errors.zone_needed', ['site' => $site->name]))));
        // A waste is named by its code, its name or its regulatory code, as the file has it.
        $codes = $this->once('regulatory', fn () => DB::table('regulatory_waste_codes')->pluck('code', 'id'));
        $types = $this->once('waste_types', fn () => WasteType::query()->where('is_active', true)->orderBy('id')->get(['ulid', 'code', 'name', 'regulatory_waste_code_id'])
            ->map(fn (WasteType $type) => (object) ['ulid' => $type->ulid, 'code' => $type->code, 'name' => $type->name, 'regulatory' => $codes[$type->regulatory_waste_code_id] ?? null]));
        $type = $this->named($types, $v['waste_type'], ['code', 'name', 'regulatory']) ?? throw $unknown('waste_type', $v['waste_type']);

        $unit = $v['unit'] === null ? null : (self::LOT_UNITS[self::normalize($v['unit'])] ?? throw new RuntimeException(__('imports.errors.lot_unit', ['value' => $v['unit']])));
        $weight = $v['net_weight_kg'];
        // A quantity in kilos or tonnes is a weight.
        if ($weight === null && $v['quantity'] !== null && in_array($unit, ['kg', 't'], true)) {
            $weight = (string) ((float) $v['quantity'] * ($unit === 't' ? 1000 : 1));
        }
        $counted = $v['quantity'] !== null && ! in_array($unit, ['kg', 't'], true);
        $estimated = $v['weight_estimated'] === null ? false
            : (self::YES_NO[self::normalize($v['weight_estimated'])] ?? throw new RuntimeException(__('imports.errors.yes_no', ['field' => __('imports.fields.waste_lots.weight_estimated'), 'value' => $v['weight_estimated']])));
        $packaging = $v['packaging'] === null ? null : ($this->named($this->once('packaging', fn () => DB::table('packaging_types')->where('is_active', true)->get(['code', 'name'])
            ->map(fn ($row) => (object) ['code' => $row->code, 'names' => array_values((array) json_decode((string) $row->name, true))])), $v['packaging'], ['code', 'names'])?->code
            ?? throw $unknown('packaging', $v['packaging']));
        $order = $v['manufacturing_order'] === null ? null : (ProductionOrder::query()->where('order_number', $v['manufacturing_order'])->value('ulid') ?? throw $unknown('manufacturing_order', $v['manufacturing_order']));
        $step = $v['step'] === null ? null : (ProductionData::steps((int) app(TenantContext::class)->companyId())->get(['code', 'name'])
            ->first(fn ($row) => in_array(self::normalize($v['step']), array_map(self::normalize(...), [$row->code, ...array_values((array) json_decode((string) $row->name, true))]), true))?->code
            ?? throw $unknown('step', $v['step']));

        $material = $v['material'] === null ? null : $this->known(RawMaterial::class, 'reference', $v['material'], 'waste_lots.material');
        $materialUnit = $v['material_unit'] === null ? null : (self::UNITS[self::normalize($v['material_unit'])] ?? throw new RuntimeException(__('imports.errors.unit', ['value' => $v['material_unit']])));
        if ($material === null && ($v['material_quantity'] !== null || $materialUnit !== null)) {
            throw new RuntimeException(__('imports.errors.material_needed'));
        }

        // Not weighed: metres of a fabric with its laize and grammage weigh what they weigh, an estimate.
        if ($weight === null && ($kg = $this->fabricKg($material, $v['material_quantity'], $materialUnit)) !== null) {
            [$weight, $estimated] = [$kg, true];
        }

        $input = array_filter([
            'site' => $site->ulid, 'zone' => $zone->ulid, 'waste_type' => $type->ulid,
            'raw_material' => $material?->getAttribute('ulid'), 'material_quantity' => $v['material_quantity'], 'material_unit' => $materialUnit,
            'net_weight_kg' => $weight === null ? null : (string) round((float) $weight, 3), 'weight_estimated' => $estimated,
            'quantity' => $counted ? (string) round((float) $v['quantity'], 3) : null, 'unit' => $counted ? $unit : null,
            'packaging_type' => $packaging, 'package_count' => $v['package_count'], 'generated_at' => $v['generated_at'], 'notes' => $v['notes'],
            'production_order' => $order, 'production_step' => $step,
            'extra_attributes' => $v['external_reference'] === null ? null : ['import_reference' => $v['external_reference']],
        ], fn ($value) => $value !== null);
        // The rules of the lot form, word for word.
        $validator = Validator::make($input, StoreWasteLotRequest::lotRules((string) $site->ulid));
        if ($validator->fails()) {
            throw new RuntimeException((string) $validator->errors()->first());
        }
        try {
            app(CreateWasteLot::class)->handle(StoreWasteLotRequest::dataFrom($validator->validated(), null, $this->source), $actor);
        } catch (ValidationException $error) {
            throw new RuntimeException((string) (collect($error->errors())->flatten()->first() ?? __('imports.errors.unexpected')));
        }
        $this->sitesTouched[(int) $site->id] = true;

        return 'created';
    }

    /**
     * A lot imported before, read again: still on site and without a weight, it takes the one the file gives, else the one
     * its fabric gives (an estimate), recorded as a weighing; otherwise it is left as it is.
     *
     * @param  array<string, mixed>  $v
     */
    private function weighImported(WasteLot $lot, array $v): string
    {
        if ($lot->net_weight_kg !== null || ! $lot->status->isTransformable()) {
            return 'unchanged';
        }
        $unit = $v['material_unit'] === null ? null : (self::UNITS[self::normalize($v['material_unit'])] ?? null);
        $material = $v['material'] === null ? null : RawMaterial::query()->where('reference', $v['material'])->first();
        $weight = $v['net_weight_kg'] ?? $this->fabricKg($material, $v['material_quantity'], $unit);
        if ($weight === null) {
            return 'unchanged';
        }
        $measured = $v['net_weight_kg'] !== null && $v['weight_estimated'] !== null && (self::YES_NO[self::normalize($v['weight_estimated'])] ?? true) === false;
        $basis = $measured ? 'measured' : 'estimated';
        $kg = (string) round((float) $weight, 3);
        $lot->forceFill(['net_weight_kg' => $kg, 'weight_basis' => $basis, 'updated_by_user_id' => $this->actor?->id])->save();
        WasteLotEvent::record($lot, 'weighed', ['weight_kg' => $kg, 'weight_source' => 'computed', 'payload' => ['previous_weight_kg' => null, 'weight_basis' => $basis],
            'source' => $this->source, 'user_id' => $this->actor?->id]);
        $this->sitesTouched[(int) $lot->site_id] = true;

        return 'updated';
    }

    /** What metres of a fabric weigh, with its laize and grammage; null for anything else or when one is missing. */
    private function fabricKg(?RawMaterial $material, mixed $quantity, ?string $unit): ?string
    {
        if ($material === null || $quantity === null) {
            return null;
        }
        $unit ??= DB::table('units')->where('id', $material->getAttribute('unit_id'))->value('code');
        $kg = $unit === 'm' ? CuttingWaste::kilograms((string) $quantity, 'm', $material->getAttribute('width_cm'), $material->getAttribute('grammage_gsm'), null) : null;

        return $kg === null || bccomp($kg, '0', 3) <= 0 ? null : $kg;
    }

    /**
     * @param  \Closure(): Collection<int, object>  $load
     * @return Collection<int, object>
     */
    private function once(string $key, \Closure $load): Collection
    {
        return $this->cache[$key] ??= $load();
    }

    /**
     * The row a value of the file names, compared without case, accents, spaces or punctuation; columns tried in order.
     *
     * @param  Collection<int, object>  $rows
     * @param  list<string>  $columns
     */
    private function named(Collection $rows, string $value, array $columns): ?object
    {
        $wanted = self::normalize($value);
        foreach ($columns as $column) {
            $found = $rows->first(fn (object $row) => in_array($wanted, array_map(fn ($name) => self::normalize((string) $name), (array) ($row->{$column} ?? [])), true));
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function codeFrom(string $name): string
    {
        return mb_substr(Str::upper(Str::slug($name, '-')) ?: Str::upper(Str::random(8)), 0, 40);
    }

    private function parse(mixed $cell, string $type, string $field): mixed
    {
        $text = trim((string) ($cell ?? ''));
        if ($text === '') {
            return null;
        }
        $label = fn () => __('imports.errors.format.'.$type, ['value' => $text]);

        return match ($type) {
            'integer' => preg_match('/^\d+([.,]0+)?$/', $number = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $text) ?? '') ? (int) $number : throw new RuntimeException($label()),
            'decimal' => is_numeric($number = str_replace(',', '.', preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $text) ?? '')) && (float) $number >= 0 ? (string) round((float) $number, 6) : throw new RuntimeException($label()),
            'date' => $this->date($cell, $text) ?? throw new RuntimeException($label()),
            default => mb_substr($text, 0, 191),
        };
    }

    private function date(mixed $cell, string $text): ?string
    {
        // A date cell of a spreadsheet arrives as a day count.
        if (is_numeric($cell) && (float) $cell > 20000 && (float) $cell < 80000) {
            return ExcelDate::excelToDateTimeObject((float) $cell)->format('Y-m-d');
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'd/m/y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $text);
                if ($date !== null && $date->format($format) === $text) {
                    return $date->format('Y-m-d');
                }
            } catch (Throwable) {
                // Not this format: try the next one.
            }
        }

        return null;
    }

    private static function normalize(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($text)));
    }
}

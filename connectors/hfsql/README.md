# DivaWaste connector for DIVA ERP (HFSQL)

Sends the data of a DIVA ERP database (HFSQL, PC SOFT) to DivaWaste, automatically:

| ERP (HFSQL) | DivaWaste |
|---|---|
| `TauxChange` + `Devise` | Exchange rates (when prices are sent): each currency against the one whose rate is 1 (1 EUR = 3.358 DT), from the day it was last changed. DivaWaste converts an amount in another currency at the rate of its date; a rate typed in DivaWaste for the same day is kept |
| `Fournisseur` | Suppliers |
| `Client` | Clients |
| `MP` + `MP_Famille` (fabric, trims, packaging, raw material families) | Raw materials, with their unit, nature and, for a fabric, its width (`Dimensions`) and its grammage: written in its name or composition ("245g", "60GR", "250g/m²"), else that of the same supplier quality in another colour (`EN080-75-148` and `EN080-87-148`). Else a typical grammage of its sub-family (`MP_SFamille`: lining 80, interlining 40, knit 180, woven 240…, `typical_grammage` in the configuration), sent as an estimate: shown "≈", replaced by one typed in DivaWaste and never replacing it. The laize: `Dimensions`, else the one its spreads are laid at, else the one its name ends with. **Supplied by the client** (work "à façon") when the company never bought it: no purchase invoice (`LigneAchat`), purchase order (`LigneCmdAchat`) or supplier price (`FournisseurMP`); it costs the company nothing (`client_supplied: "none"` turns this off). A material it buys has a **reference price**: its last purchase invoice, else its last purchase order, else its supplier's last price, in that document's currency (when prices are sent), the estimate of its cost when no received lot is priced |
| `Article` + `Nomenclature` (articles of the OFs sent) | Articles and their bill of materials (a material listed twice: quantities added) |
| `OFabrication` (started or created since `since`) | OFs, with their status: completed when closed (`CloturerLe`), when every planned piece was shipped, or at a finishing stage (`IDStepOF`, `of_steps.completed`); in progress when some pieces left or at any other stage; else planned. A completed OF ends on its end date, else its closing day, else its last shipment |
| `DetOFTaille` | The size run of each OF (pieces per size); new sizes join the company's sizes |
| `Matelas` (+ `DetTailleMatela`, `OrdreCoupeOF` for its OF) | The spreads of the OF's cutting tab: fabric, length of a layer, plies, laize, cut date |
| `Colis` → `Expedition` | Produced lots: one per OF and shipment, its pieces, delivered on the shipment date |
| `DetailCmdSSTraitance` → `CmdSSTraitance` | OF expenses (subcontracting): price of a piece × pieces the OF shipped, one per OF and subcontracting order (when prices are sent) |
| `LigneFac` → `Facture`, else `Article.PrixFac` | The selling price of each OF (when prices are sent): a client order of its own, `CMD-<OF>`, its client, article and pieces, at the price its article was invoiced at when it was made (the last invoice up to its last shipment, else its end, else its start; none before: the first after), else the article's price; in the invoice's currency. The OF names the order: its revenue and gain are known. DivaWaste converts them into the company's currency at the exchange rate of the day ordered |
| `MvtStock` type 1 + `MP_Lot` (named after its purchase order `CmdAchat`) | Received lots, with the supplier of the order and a price: the order line, else the last purchase invoice (`LigneAchat`) up to the reception, else the supplier's last price (`FournisseurMP`), else the value of the material sheet. A lot of a material the client supplies has no price |
| `MvtStock` types 6, 7 (issues) less 14, 15, 17 (returns), per OF and material; type 21 for a roll sent to a subcontractor that the cutting room never cut (each such move once: the ERP writes it twice) | Consumption of the OFs. Type 20 (rolls sent to the cutting room) is not consumption: the roll counts by its type 7, the metres it really gave. It is sent beside, each roll once, as what the store delivered to the cutting room (« métrage livré magasin »): delivered and neither cut nor waste is the missing metres of the fabric balance |
| `MvtStock` type 23 into store 18 "MAGASIN VALORISATION DES DECHETS" | Waste lots: the offcut, its fabric and its length; DivaWaste weighs it as an estimate, metres × laize × grammage (an offcut sent before without a weight takes it when sent again) |

It only **reads** the ERP (SELECT) and only **calls out** to DivaWaste (HTTPS, port 443). Nothing to open on the network.
It uses DivaWaste's import API (`POST /api/v1/production/imports/run`), the same one as the import screen: a line already
in DivaWaste is updated, never duplicated, and an offcut already sent (its ERP movement id) is never created twice.

## What is needed

- A Windows machine of the client's network that reaches the HFSQL server (port 4900) and the internet.
- The **HFSQL ODBC driver** (64-bit), from PC SOFT (it comes with the HFSQL Control Center / the WinDev runtime).
- Windows PowerShell 5.1 (standard on Windows 10/11 and Windows Server 2016+).
- In HFSQL: a **read-only user** for the connector (better than `admin`).
- In DivaWaste: an **API key** made by the administrator of the company (*Settings → API keys*). The key acts with the
  rights of the person who made it: production, lot creation on the site of the offcuts, and costs (for the prices).
- In DivaWaste: the **site** that receives the offcuts and the **waste type** they are (for example `CHUTES`).

## Install

1. Copy this folder to the machine, for example `C:\DivaWaste\connector`.
2. Double-click **`Start-Connector.cmd`**. The window holds every setting:
   - **ERP (HFSQL)**: server, port, database, user, password; *Tester la connexion ERP* says how many OFs it sees.
   - **DivaWaste**: address and API key; *Tester et charger les sites* says whose key it is (person and company) and
     fills the lists of sites and waste types.
   - **Chutes**: the site, zone (empty: the storage area of the site) and waste type of the offcuts, and, chosen from
     the ERP's own lists once *Tester la connexion ERP* has worked, the **ERP store** the workshop puts its offcuts in
     (`Magasin`) and the **movement** that puts them there (`TypeMvt`; choosing the store proposes the movements that
     enter it). Under them, how many offcuts that choice finds since the start date: as many waste lots.
   - **Envoi**: from when, prices or not, every material or only those used, every how many minutes.
3. **Enregistrer** writes `config.json`. The HFSQL password and the API key are kept there encrypted (Windows DPAPI):
   only the Windows user who saved them, on this machine, can read them back.
4. **Aperçu** writes what would be sent to `export\` (nothing is sent); **Vérifier** has DivaWaste check every line
   without writing (the articles of materials not sent yet are reported: normal on a first check); **Envoyer
   maintenant** sends. Every run shows, line by line, what it read, sent, and what DivaWaste refused and why.
5. **Planifier** runs it every N minutes as this Windows user, even when nobody is signed in (it asks the Windows
   password once); the status bar shows the last and the next run. **Arrêter** removes the schedule.

Without the window: `DivaWasteConnector.ps1` takes the same `config.json` (commands below), and
`Install-ScheduledTask.ps1` schedules it.

## config.json

| Key | Meaning |
|---|---|
| `hfsql` | Server, port (4900), database (`scoop`), user and password of HFSQL |
| `divawaste.url` | Address of DivaWaste, e.g. `https://greengenius.earth` |
| `since` | The OFs, consumptions, receptions and offcuts from this date on (`yyyy-mm-dd`) |
| `material_families` | `MP_Famille` ids sent as raw materials (1 fabric, 2 trims, 3 packaging, 10 raw material) |
| `fabric_family` | The family of fabrics: a fabric without a unit is in metres, and its offcuts are `waste.waste_type` |
| `natures` | DivaWaste nature of each family (`tissu`, `fil`, `fourniture`, `emballage`, `chimique`, `autre`) |
| `materials_scope` | `used`: only the materials of the articles, OFs, receptions and offcuts sent; `all`: every one of the families |
| `send_prices` | Prices of the received lots, subcontracting expenses and selling prices of the OFs (the API key needs the right to see costs) |
| `currencies` | ERP currency id (`Devise`) → ISO code |
| `default_currency` | Currency of a price whose ERP currency is not known |
| `waste.stores` / `waste.movement_types` | The store(s) of waste and the movement type(s) that put offcuts there (18 / 23 in DIVA ERP), chosen in the window; none chosen: no offcut is sent |
| `waste.site` / `waste.zone` / `waste.waste_type` | Where the offcuts go in DivaWaste (code or name); no zone: the storage area of the site |
| `of_steps` | ERP stages (`StepOF`) that still plan an OF (`planned`) and that end it (`completed`) |
| `subcontracting.exclude_tiers` | Subcontractors (`Tiers`) left out of the expenses: the company's own workshop |
| `client_supplied` | `auto` (default): a material the company never bought is supplied by the client and costs it nothing; `none`: no material is said to be |
| `typical_grammage` | The grammage (g/m²) a fabric without one is estimated at, by ERP sub-family (`by_subfamily`), else `default` |
| `chunk_rows` | Lines per call (500 is safe for the server's time limit) |

## Commands

| Command | Does |
|---|---|
| `-SetKey` | Keeps the API key in `api-key.dat` (or enter it in the window, or set `DIVAWASTE_API_KEY`) |
| `-Export` | Writes what would be sent to `export\`, sends nothing |
| `-DryRun` | DivaWaste checks every line and writes nothing (a first check reports the articles of materials not sent yet: normal) |
| `-Only materials,articles` | Only those kinds of data |
| `-Full` | Every line again, not only what changed |

## How it works

- **Only what changed:** each line sent leaves a fingerprint in `state\`. A line DivaWaste refused is sent again next
  time; the reason is in the log (`WARN`, the first 20 of each kind of data) and every refused line in
  `logs\refused-<kind>.csv`. Delete `state\` to send everything again.
- **A check (`-DryRun`, *Vérifier*) writes nothing:** the articles, OFs, lots and consumptions that name materials or
  OFs sent in the same run cannot find them, since the check did not create them. They are counted as `waiting`, not
  refused: they go through on the real send, which creates each kind of data before the next.
- **References:** the ERP sometimes gives one code to several rows (an article in two colours, two OFs with one
  number). The first keeps the code, the others get `code-<ERP id>`; once given, a reference never changes
  (`state\references.json`).
- **Offcuts:** one waste lot per movement into the waste store, with the fabric and its length (`material_quantity`
  in m): DivaWaste prices it from the fabric's received lots and traces it to its fabric. It is not weighed: it is
  weighed in DivaWaste, or its weight is estimated once the fabric has its width and grammage.
- **Not sent:** a line removed from a bill of materials in the ERP stays in DivaWaste; OFs older than `since`.

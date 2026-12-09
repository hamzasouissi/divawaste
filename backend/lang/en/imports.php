<?php

// Import of the production data: name of the expected information and messages per line.
return [
    'targets' => [
        'clients' => 'Clients', 'suppliers' => 'Suppliers', 'materials' => 'Raw materials', 'articles' => 'Articles',
        'orders' => 'Orders', 'manufacturing_orders' => 'Manufacturing orders', 'of_sizes' => 'Sizes of the OFs', 'spreads' => 'Spreads (cutting)',
        'received_lots' => 'Received lots (materials)', 'consumptions' => 'Materials consumed per order', 'produced_lots' => 'Produced lots',
        'expenses' => 'Production expenses', 'invoices' => 'Customer invoices', 'waste_lots' => 'Waste lots', 'exchange_rates' => 'Exchange rates',
    ],
    'fields' => [
        'clients' => ['code' => 'Code', 'name' => 'Name', 'country_code' => 'Country (code)', 'contact_name' => 'Contact', 'email' => 'Email', 'phone' => 'Phone'],
        'suppliers' => ['code' => 'Code', 'name' => 'Name', 'country_code' => 'Country (code)', 'contact_name' => 'Contact', 'email' => 'Email', 'phone' => 'Phone'],
        'materials' => [
            'reference' => 'Reference', 'name' => 'Description', 'category' => 'Category', 'supplier' => 'Default supplier', 'unit' => 'Unit (m, kg, piece)', 'color_label' => 'Colour', 'waste_type' => 'Waste type produced',
            'grammage_gsm' => 'Weight (g/m²)', 'grammage_estimated' => 'Estimated weight (yes / no)', 'width_cm' => 'Width (cm)', 'nature' => 'Nature (fabric, thread, trim, packaging, chemical, other)', 'unit_weight_kg' => 'Weight of one piece (kg)', 'batch_number' => 'Received batch no.', 'received_on' => 'Reception date', 'batch_quantity' => 'Quantity received',
            'supplied_by_client' => 'Supplied by the client (yes / no)', 'reference_price' => 'Reference price (last purchase)', 'reference_price_currency' => 'Currency of the reference price', 'reference_price_on' => 'Date of the reference price', 'reference_price_source' => 'Origin of the price (invoice, order, supplier)',
        ],
        'articles' => [
            'reference' => 'Reference', 'name' => 'Description', 'family' => 'Family', 'client' => 'Client', 'material' => 'Raw material',
            'quantity_per_piece' => 'Consumption per piece',
        ],
        'orders' => [
            'order_number' => 'Order no.', 'client' => 'Client', 'article' => 'Article', 'quantity' => 'Quantity', 'unit_price' => 'Unit selling price excl. tax',
            'ordered_on' => 'Order date', 'due_on' => 'Delivery date', 'currency' => 'Currency of the prices', 'status' => 'Status',
        ],
        'manufacturing_orders' => [
            'order_number' => 'Manufacturing order no.', 'article' => 'Article', 'quantity_planned' => 'Planned quantity', 'quantity_produced' => 'Produced quantity',
            'customer_order' => 'Order no.', 'client' => 'Client', 'started_on' => 'Start date', 'finished_on' => 'End date',
            'step' => 'Stage', 'site' => 'Site', 'pieces_done' => 'Pieces done at the stage', 'material' => 'Material consumed',
            'consumed_quantity' => 'Quantity consumed', 'batch_number' => 'Batch no. of the material', 'status' => 'Status (planned, in progress, completed, cancelled)',
        ],
        'of_sizes' => ['manufacturing_order' => 'Manufacturing order no.', 'size' => 'Size', 'quantity' => 'Quantity'],
        'spreads' => [
            'manufacturing_order' => 'Manufacturing order no.', 'material' => 'Fabric (reference)', 'length_m' => 'Length of a layer (m)', 'layers_planned' => 'Layers planned',
            'layers_done' => 'Layers done', 'width_cm' => 'Width (cm)', 'grammage_gsm' => 'Grammage (g/m²)', 'efficiency_pct' => 'Marker efficiency (%)',
            'cut_on' => 'Cut on', 'notes' => 'Notes', 'external_reference' => 'External reference of the spread',
        ],
        'received_lots' => [
            'material' => 'Raw material (reference)', 'batch_number' => 'Received lot number', 'supplier' => 'Supplier of the delivery', 'supplier_batch_reference' => 'Supplier\'s lot number',
            'received_on' => 'Received on', 'batch_quantity' => 'Quantity received', 'unit_price' => 'Unit price excl. tax', 'total_amount' => 'Amount excl. tax', 'delivery_cost' => 'Delivery cost',
            'currency' => 'Currency', 'delivery_note' => 'Delivery note', 'invoice_reference' => 'Supplier invoice', 'external_reference' => 'External reference',
        ],
        'consumptions' => [
            'manufacturing_order' => 'Manufacturing order number', 'material' => 'Raw material (reference)', 'consumed_quantity' => 'Quantity consumed', 'batch_number' => 'Received lot number',
            'step' => 'Stage', 'site' => 'Site', 'consumed_on' => 'Date', 'delivered_quantity' => 'Delivered to the cutting room',
        ],
        'produced_lots' => [
            'lot_number' => 'Produced lot number', 'manufacturing_order' => 'Manufacturing order number', 'quantity' => 'Quantity produced', 'produced_on' => 'Produced on', 'status' => 'Status',
            'delivered_on' => 'Delivered on', 'step' => 'Stage', 'site' => 'Site', 'external_reference' => 'External reference',
        ],
        'expenses' => [
            'manufacturing_order' => 'Manufacturing order number', 'reference' => 'Supporting document (number)', 'description' => 'Description', 'amount' => 'Amount excl. tax', 'category' => 'Category',
            'incurred_on' => 'Date', 'supplier' => 'Supplier / payee', 'currency' => 'Currency',
        ],
        'invoices' => [
            'number' => 'Invoice number', 'customer_order' => 'Order number', 'amount' => 'Amount excl. tax', 'kind' => 'Type (invoice, credit note)', 'issued_on' => 'Date',
            'manufacturing_order' => 'Manufacturing order number', 'currency' => 'Currency',
        ],
        'exchange_rates' => [
            'currency' => 'Currency', 'rate' => 'Rate (1 unit of the currency is worth…)', 'quote_currency' => 'In currency (the company\'s by default)', 'valid_from' => 'Valid from',
        ],
        'waste_lots' => [
            'site' => 'Site', 'zone' => 'Zone', 'waste_type' => 'Waste type', 'net_weight_kg' => 'Weight (kg)', 'weight_estimated' => 'Estimated weight (yes / no)',
            'quantity' => 'Quantity', 'unit' => 'Unit (kg, t, l, m³, piece)', 'packaging' => 'Packaging', 'package_count' => 'Number of packages', 'generated_at' => 'Lot date',
            'manufacturing_order' => 'MO number', 'step' => 'Production step', 'notes' => 'Remarks', 'external_reference' => 'Your lot reference',
            'material' => 'Raw material', 'material_quantity' => 'Quantity of material', 'material_unit' => 'Unit of the material (m, kg, piece)',
        ],
    ],
    'errors' => [
        'amount_mismatch' => 'The amount does not match the quantity multiplied by the unit price.',
        'unknown_lot' => 'The received lot ":lot" does not exist for the material ":material". Import the received lots first, or leave the column empty (lot not specified).',
        'lot_of_other_order' => 'The produced lot ":lot" already belongs to another manufacturing order.',
        'order_of_other' => 'The manufacturing order ":of" does not belong to the order ":order".',
        'invoice_of_other_order' => 'The invoice ":number" is already recorded on another order.',
        'currency' => 'Unknown currency: ":value" (three-letter code, for example TND or EUR).',
        'unreadable' => 'This file cannot be read. It must contain a heading line followed by at least one line (Excel or CSV).',
        'column_required' => 'Say which column holds ":field".',
        'required' => '":field" is empty.',
        'unknown' => 'Unknown :what: ":value".',
        'nature' => 'Unknown nature: “:value” (expected: fabric, thread, trim, packaging, chemical or other).',
        'unit' => 'Unknown unit: ":value" (expected: m, kg or piece).',
        'material_needed' => 'A quantity of material needs its raw material.',
        'size_not_in_grid' => 'The size ":size" is not in the grid ":grid" of this OF.',
        'spread_fabric' => 'A spread is made of a fabric counted in metres: ":material" is not.',
        'spread_size' => 'A spread is between 0 and 100 m long and has at least one layer.',
        'spread_of_other_order' => 'The spread ":spread" already belongs to another OF.',
        'unexpected' => 'This line could not be saved.',
        'site_rights' => 'You may not create lots on the site ":site".',
        'zone_needed' => 'The site ":site" has several zones and no storage area: give the zone.',
        'lot_unit' => 'Unknown unit: ":value" (expected: kg, t, l, m³ or piece).',
        'yes_no' => '":field": ":value" is neither yes nor no.',
        'rate' => 'An exchange rate links two different currencies and is above 0.',
        'format' => [
            'integer' => '":value" is not a whole number.',
            'decimal' => '":value" is not a number.',
            'date' => '":value" is not a recognised date (DD/MM/YYYY or YYYY-MM-DD).',
            'text' => '":value" is not valid.',
        ],
    ],
    'feeds' => [
        'errors' => [
            'address' => 'The address must start with https:// and lead to a server reachable from the internet.',
            'download' => 'The address could not be read (server not found or error response).',
        ],
    ],
];

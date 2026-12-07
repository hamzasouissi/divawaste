<?php

return [
    'stock' => [
        'threshold_warning' => [
            'title' => 'Stock limit almost reached — :site',
            'body' => 'Stock is at :quantity for a limit of :max_quantity (:scope).',
        ],
        'threshold_exceeded' => [
            'title' => 'Stock limit exceeded — :site',
            'body' => 'Stock is at :quantity, above the limit of :max_quantity by :excess (:scope). Plan a pickup.',
        ],
        'threshold_unverifiable' => [
            'title' => 'Stock limit cannot be verified — :site',
            'body' => 'Limit of :max_quantity (:scope): the known quantity is :quantity, but :unweighed_lots lot(s) cannot be counted in this unit (:lots): weight, quantity or number of packages not on record. The limit is not exceeded on what is known, and it cannot be called respected: complete these lots.',
        ],
    ],
    'capacity' => [
        'space_warning' => ['title' => 'Zone almost full — :scope', 'body' => 'The room of the zone is :pct % used (:detail). No lot is refused; think about making room.'],
        'space_exceeded' => ['title' => 'Zone room exceeded — :scope', 'body' => 'The room of the zone is :pct % used (:detail): its capacity is exceeded. Lots are still accepted; make room or review the capacity of the zone.'],
        'space_unverifiable' => ['title' => 'Zone room cannot be verified — :scope', 'body' => 'The known room is at least :pct % used (:detail), but :missing lot(s) cannot be counted (:lots): volume or packaging not on record. This is not a confirmed exceedance; the occupancy cannot be called within capacity.'],
        'load_warning' => ['title' => 'Zone load almost reached — :scope', 'body' => 'The zone bears :detail (:pct % of its maximum load).'],
        'load_exceeded' => ['title' => 'Zone load exceeded — :scope', 'body' => 'The zone bears :detail: its maximum load is exceeded by :excess. Lots are still accepted; move or evacuate lots.'],
        'load_unverifiable' => ['title' => 'Zone load cannot be verified — :scope', 'body' => 'Known weight: :detail, but :missing lot(s) are not weighed (:lots). This is not a confirmed exceedance; the load cannot be called respected: weigh these lots.'],
        'site_warning' => ['title' => 'Site capacity almost reached — :site', 'body' => 'The site holds :detail (:pct % of its maximum weight), all zones together.'],
        'site_exceeded' => ['title' => 'Site capacity exceeded — :site', 'body' => 'The site holds :detail, all zones together: its maximum weight is exceeded by :excess. Lots are still accepted; plan a pickup.'],
        'site_unverifiable' => ['title' => 'Site capacity cannot be verified — :site', 'body' => 'Known weight on the site: :detail, but :missing lot(s) are not weighed (:lots). This is not a confirmed exceedance; the capacity cannot be called respected: weigh these lots.'],
    ],
    'contract' => [
        'activated' => ['title' => 'Contract :number in force', 'body' => ':company put contract ":title" in force.'],
        'ending_soon' => ['title' => 'Contract :number ends soon', 'body' => 'Contract ":title" with :company ends on :date.'],
        'pickup_due' => ['title' => 'Pickup due :when: contract :number', 'body' => 'Contract ":title" with :partner plans a pickup on :date and none is requested: prepare the request.'],
        'terminated' => ['title' => 'Contract :number terminated', 'body' => ':company ended contract ":title" on :date.'],
    ],
    'marketplace' => [
        'listing_published' => ['title' => 'New listing on the bourse — :title', 'body' => 'Listing :number (:waste_type) matches the waste you accept. Read it and make an offer.'],
        'offer_received' => ['title' => 'New offer — listing :number', 'body' => ':buyer made an offer on listing ":title". Accept it, refuse it or make a counter-offer.'],
        'counter_offer' => ['title' => 'Counter-offer — listing :number', 'body' => 'A new proposal waits for your answer on listing ":title".'],
        'offer_accepted' => ['title' => 'Proposal accepted — listing :number', 'body' => 'The deal on listing ":title" is made. A draft pickup was prepared at the agreed price.'],
        'offer_refused' => ['title' => 'Proposal refused — listing :number', 'body' => 'The negotiation on listing ":title" was refused.'],
        'offer_withdrawn' => ['title' => 'Offer withdrawn — listing :number', 'body' => ':buyer withdrew its offer on listing ":title".'],
        'listing_closed' => ['title' => 'Listing closed — :number', 'body' => 'Listing ":title" is closed: :reason. Your negotiation has ended.'],
        'reasons' => ['sold_to_another' => 'the lots went to another buyer', 'listing_cancelled' => 'the seller withdrew the listing', 'listing_expired' => 'its closing date passed'],
        'pickup_note' => 'Deal of the bourse, listing :number: the agreed price is applied at reception.',
    ],
    'pickup' => [
        'requested' => ['title' => 'New pickup request :number', 'body' => ':company requests a pickup on :date at site :site (:lots lot(s): :quantity).'],
        'confirmed' => ['title' => 'Pickup :number confirmed', 'body' => ':provider confirmed pickup :number for :date.'],
        'refused' => ['title' => 'Pickup :number refused', 'body' => ':provider refused pickup :number. Reason: :reason'],
        'transport_requested' => ['title' => 'Transport to confirm — pickup :number', 'body' => ':provider confirmed pickup :number of :company for :date. You are its transporter: confirm that you carry it on that day, or refuse.'],
        'awaiting_transporter' => ['title' => 'Pickup :number: waiting for the transporter', 'body' => ':provider confirmed pickup :number for :date. It will be confirmed once :transporter confirms the transport.'],
        'transport_confirmed' => ['title' => 'Pickup :number confirmed', 'body' => ':transporter confirmed the transport of pickup :number on :date to :provider. The pickup is confirmed.'],
        'transport_refused' => ['title' => 'Transport of pickup :number refused', 'body' => ':transporter refuses to carry pickup :number. Reason: :reason. The lots go back to stock; request the pickup with another transporter.'],
        'cancelled' => ['title' => 'Pickup :number cancelled', 'body' => ':company cancelled pickup :number. Reason: :reason'],
        'collected' => ['title' => 'Pickup :number loaded', 'body' => 'The lots of pickup :number left the site (:quantity at departure).'],
        'requirements_unmet_at_loading' => ['title' => 'Pickup :number loaded — a requirement is not met', 'body' => 'The lots of pickup :number left the site (:quantity at departure, :left lot(s) left on site). On what left, your requirements are not all met: :requirements. You may raise it with :company before reception.'],
        'requirement_exception' => ['title' => 'Pickup :number left under a requirement of :provider', 'body' => 'On what was loaded (:quantity), a blocking requirement of :provider is no longer met: :requirements. The departure is not undone; say why on the pickup page.'],
        'received' => ['title' => 'Pickup :number received', 'body' => ':provider received :quantity for pickup :number.'],
        'variance_flagged' => ['title' => 'Discrepancy at reception on pickup :number', 'body' => ':flagged lot(s) received outside tolerance: :received received for :departure at departure.'],
        'completed' => ['title' => 'Pickup :number closed', 'body' => 'Pickup :number is closed.'],
    ],
    'accreditation' => [
        'expiring_soon' => ['title' => 'Accreditation expiring soon — :provider', 'body' => 'Accreditation :reference of :provider expires on :date (in :days days).'],
        'expired' => ['title' => 'Accreditation expired — :provider', 'body' => 'Accreditation :reference of :provider expired on :date. This provider can no longer be selected until it is renewed.'],
        'reviewed' => ['title' => 'Accreditation :reference: :status', 'body' => 'Your accreditation :reference was reviewed by the platform. Decision: :status.'],
    ],
    'authorization' => [
        'usage_high' => ['title' => 'Authorisation :reference almost used up', 'body' => 'A limit of authorisation :reference (:waste_type) is :pct % used. Plan a new one: without it, the next pickups will be blocked.'],
        'expiring_soon' => ['title' => 'Authorisation :reference ends on :date', 'body' => 'Authorisation :reference (:waste_type) ends on :date, in :days day(s). Without a new one, pickups of this waste will be blocked.'],
    ],
    'document' => [
        'signature_requested' => ['title' => 'Tracking slip :number to sign', 'body' => 'Tracking slip :number is waiting for your signature.'],
        'signed_copy_requested' => ['title' => 'Tracking slip :number: signed copy to attach', 'body' => 'Every party has signed tracking slip :number. Attach the scan of the copy signed by hand to close it.'],
        'certificate_uploaded' => ['title' => 'Certificate uploaded for pickup :number', 'body' => ':provider uploaded a certificate for pickup :number.'],
    ],
    'report' => [
        'ready' => ['title' => 'Your report is ready', 'body' => 'Report ":name" is available for download.'],
        'failed' => ['title' => 'Report generation failed', 'body' => 'Report ":name" could not be generated.'],
    ],
    'payment' => [
        'declared' => ['title' => 'Bank transfer declared — :company', 'body' => ':company declares a transfer of :amount for invoice :invoice.'],
        'reviewed' => ['title' => 'Transfer :status — invoice :invoice', 'body' => 'Your transfer of :amount for invoice :invoice was :status.'],
    ],
    'invoice' => [
        'issued' => ['title' => 'New invoice :invoice', 'body' => 'Invoice :invoice for :amount is available. Due: :due_date.'],
    ],
    'subscription' => [
        'activated' => ['title' => 'Your DivaWaste subscription is active', 'body' => 'The :plan plan of :company is active since :start. Your first invoice :invoice, for :amount, is available under My subscription. Payment due: :due_date, by bank transfer.'],
        'trial_ending' => ['title' => 'Your free trial ends on :date', 'body' => ':days days of trial remain. Choose a plan to keep using DivaWaste.'],
    ],
    'upcycling' => [
        'catalogue_request' => ['title' => 'Catalogue request — :buyer', 'body' => ':buyer sent a request from your catalogue (product: :product). Answer it or make it an order.'],
    ],
    'company' => [
        'pending_review' => ['title' => 'Registration to review — :company', 'body' => ':company (:type) is waiting for its registration to be reviewed.'],
    ],
];

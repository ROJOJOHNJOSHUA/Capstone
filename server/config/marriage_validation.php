<?php

/*
 * OCR-only booking is opt-in and must be explicitly authorized by the parish.
 * The default keeps official authenticity verification mandatory. Local
 * synthetic-fixture tests use a separate localhost-only gate.
 */
return [
    'authorized' => false,
    'booking_approval' => [
        'mode' => 'authenticity_required',
        'ocr_only_authorized' => false,
    ],
    'minimum_age_years' => 18,
    'document_type_patterns' => [
        'bride_birth_certificate' => ['birth certificate', 'certificate of live birth', 'live birth'],
        'groom_birth_certificate' => ['birth certificate', 'certificate of live birth', 'live birth'],
        'bride_cenomar' => ['cenomar', 'certificate of no marriage', 'no marriage record'],
        'groom_cenomar' => ['cenomar', 'certificate of no marriage', 'no marriage record'],
        'bride_baptismal_certificate' => ['baptism', 'baptismal'],
        'groom_baptismal_certificate' => ['baptism', 'baptismal'],
        'bride_confirmation_certificate' => ['confirmation'],
        'groom_confirmation_certificate' => ['confirmation'],
        'marriage_certificate_of_sponsor' => ['marriage certificate', 'certificate of marriage', 'marriage contract'],
        'pre_cana_certificate' => ['pre cana', 'premarital', 'marriage preparation seminar', 'initial cana 101 seminar', 'cana 101 seminar'],
    ],
    'allowed_issuers' => [],
    'validity_period_days' => [],
];

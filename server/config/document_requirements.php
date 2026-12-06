<?php

/**
 * Document Requirements Configuration
 * 
 * Single source of truth for document requirements per reservation service type.
 * Future changes to document requirements should only require editing this file.
 * 
 * Structure:
 * - Service Type (key) => Array of required documents
 * - Each document has:
 *   - name: Human-readable display name
 *   - required: Boolean (true = mandatory, false = optional)
 *   - type: Unique identifier for database storage
 */

return [
    'Baptism' => [
        [
            'name' => 'Baptismal Certificate',
            'required' => true,
            'type' => 'baptismal_certificate',
        ],
        [
            'name' => 'Baptismal Certificate of Sponsor',
            'required' => true,
            'type' => 'sponsor_baptismal_certificate',
        ],
        [
            'name' => "Mother's Birth Certificate",
            'required' => true,
            'type' => 'mother_birth_certificate',
        ],
        [
            'name' => "Father's Birth Certificate",
            'required' => true,
            'type' => 'father_birth_certificate',
        ],
        [
            'name' => 'Permit of Home Church (Optional only if you are not a resident of Putiao, Pilar)',
            'required' => false,
            'type' => 'home_church_permit',
        ],
    ],

    'Marriage' => [
        [
            'name' => "Bride's Birth Certificate",
            'required' => true,
            'type' => 'bride_birth_certificate',
        ],
        [
            'name' => "Bride's CENOMAR",
            'required' => true,
            'type' => 'bride_cenomar',
        ],
        [
            'name' => "Bride's Baptismal Certificate",
            'required' => true,
            'type' => 'bride_baptismal_certificate',
        ],
        [
            'name' => "Bride's Confirmation Certificate",
            'required' => true,
            'type' => 'bride_confirmation_certificate',
        ],
        [
            'name' => "Groom's Birth Certificate",
            'required' => true,
            'type' => 'groom_birth_certificate',
        ],
        [
            'name' => "Groom's CENOMAR",
            'required' => true,
            'type' => 'groom_cenomar',
        ],
        [
            'name' => "Groom's Baptismal Certificate",
            'required' => true,
            'type' => 'groom_baptismal_certificate',
        ],
        [
            'name' => "Groom's Confirmation Certificate",
            'required' => true,
            'type' => 'groom_confirmation_certificate',
        ],
        [
            'name' => 'Marriage Certificate of Sponsor',
            'required' => true,
            'type' => 'marriage_certificate_of_sponsor',
        ],
        [
            'name' => 'Pre-Cana Seminar Certificate',
            'required' => true,
            'type' => 'pre_cana_certificate',
        ],
    ],

    'Funeral' => [
        [
            'name' => 'Death Certificate',
            'required' => true,
            'type' => 'death_certificate',
        ],
        [
            'name' => 'Burial Permit',
            'required' => true,
            'type' => 'funeral_permit',
        ],
        [
            'name' => 'Endorsement Form',
            'required' => true,
            'type' => 'endorsement_form',
        ],
        [
            'name' => 'Authority / Niche Form',
            'required' => false,
            'type' => 'authority_niche_form',
        ],
    ],

    'Mass Intention' => [
        [
            'name' => 'Payment Receipt / Proof of Payment',
            'required' => true,
            'type' => 'payment_receipt',
        ],
    ],

    'Private Mass' => [
        [
            'name' => 'Valid ID',
            'required' => true,
            'type' => 'valid_id',
        ],
    ],
];

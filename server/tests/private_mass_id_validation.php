<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../utils/private_mass_id_validation.php';
require_once __DIR__ . '/../utils/documents.php';

function privateMassIdTestAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function privateMassIdTestField(string $value, float $confidence = 0.99): array
{
    return ['valueString' => $value, 'confidence' => $confidence];
}

function privateMassIdTestStructuredAnalysis(array $overrides = []): array
{
    return [
        'documents' => [[
            'fields' => array_merge([
                'FirstName' => privateMassIdTestField('Jane'),
                'MiddleName' => privateMassIdTestField('Marie'),
                'LastName' => privateMassIdTestField('Doe'),
            ], $overrides),
        ]],
    ];
}

function privateMassIdTestLayoutAnalysis(array $contents): array
{
    return [
        'pages' => [[
            'lines' => array_map(
                static fn(string $content): array => ['content' => $content, 'confidence' => 0.99],
                $contents
            ),
        ]],
    ];
}

$tests = [
    'full structured name matches' => static function (): void {
        $result = privateMassIdValidateAnalysis(
            privateMassIdTestStructuredAnalysis(),
            'JANE M. DOE'
        );
        privateMassIdTestAssert($result['status'] === 'PASS', 'A case- and punctuation-normalized name should pass.');
    },
    'structured ID names match surname-first registered name' => static function (): void {
        $analysis = [
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Jane Marie'),
                    'MiddleName' => privateMassIdTestField('Alex'),
                    'LastName' => privateMassIdTestField('Doe'),
                ],
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Doe Jane Marie Alex');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Structured ID fields should match a registered name entered surname-first.'
        );
    },
    'different name fails' => static function (): void {
        $result = privateMassIdValidateAnalysis(
            privateMassIdTestStructuredAnalysis(['FirstName' => privateMassIdTestField('Janet')]),
            'Jane Marie Doe',
            'prebuilt-idDocument'
        );
        privateMassIdTestAssert(
            $result['status'] === 'FAILED'
                && $result['diagnostics']['name_comparison']['given_name_match'] === false
                && $result['diagnostics']['name_comparison']['surname_match'] === true
                && privateMassIdShouldUseLayoutFallback($result),
            'A different first name must fail and diagnostics should identify which name parts matched.'
        );
    },
    'confident structured mismatch cannot be overridden by another OCR line' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis([
            'FirstName' => privateMassIdTestField('Janet'),
        ]);
        $analysis['pages'] = [[
            'lines' => [['content' => 'Jane Marie Doe', 'confidence' => 0.99]],
        ]];
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'FAILED',
            'A confident structured name mismatch must remain a failure.'
        );
    },
    'name tokens in a different identity order fail' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FullName' => privateMassIdTestField('Jane Doe Marie'),
                ],
            ]],
        ], 'Jane Marie Doe', 'prebuilt-idDocument');
        privateMassIdTestAssert($result['status'] === 'FAILED', 'Matching tokens in an unrelated order must not pass.');
    },
    'conflicting middle name fails verification' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis([
            'MiddleName' => privateMassIdTestField('Different'),
        ]);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'FAILED',
            'A reliable conflicting middle name must not be ignored.'
        );
    },
    'reversed comma name matches' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FullName' => privateMassIdTestField('DOE, JANE MARIE'),
                ],
            ]],
        ], 'Jane Marie Doe');
        privateMassIdTestAssert($result['status'] === 'PASS', 'Surname-first formatting should match.');
    },
    'reversed name without comma matches' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FullName' => privateMassIdTestField('DOE JANE MARIE'),
                ],
            ]],
        ], 'Jane Marie Doe');
        privateMassIdTestAssert($result['status'] === 'PASS', 'A fully extracted reversed name should match.');
    },
    'conflicting suffixes fail verification' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis([
            'Suffix' => privateMassIdTestField('Jr.'),
        ]);
        privateMassIdTestAssert(
            privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe Sr')['status'] === 'FAILED',
            'Conflicting reliable suffixes must not be ignored.'
        );
    },
    'missing registered middle name evidence requires reupload' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis();
        unset($analysis['documents'][0]['fields']['MiddleName']);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED',
            'Incomplete extracted names must not pass based on first and last names alone.'
        );
    },
    'middle name can be confirmed from a clear OCR line' => static function (): void {
        $analysis = [
            'documents' => [[
                'fields' => [
                    'FullName' => privateMassIdTestField('DOE, JANE M.'),
                ],
            ]],
        ];
        $analysis['pages'] = [[
            'lines' => [['content' => 'Full Name: DOE, JANE M.', 'confidence' => 0.96]],
        ]];
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert($result['status'] === 'PASS', 'A complete high-confidence OCR line should fill the middle-name gap.');
    },
    'explicitly labeled ID name fields match without structured fields' => static function (): void {
        $contents = [
            'Apelyido/Last Name',
            'Rivera',
            'Mga Pangalan/Given Names',
            'Alex Robert',
            'Gitnang Apelyido/Middle Name',
            'Sample',
        ];
        $offset = 0;
        $lines = [];
        $words = [];
        foreach ($contents as $content) {
            $length = strlen($content);
            $lines[] = ['content' => $content, 'spans' => [['offset' => $offset, 'length' => $length]]];
            $words[] = [
                'content' => $content,
                'confidence' => 0.99,
                'spans' => [['offset' => $offset, 'length' => $length]],
            ];
            $offset += $length + 1;
        }
        $analysis = [
            'pages' => [[
                'lines' => $lines,
                'words' => $words,
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Alex Robert Sample Rivera');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Clearly labeled, high-confidence given, middle, and last names should match.'
        );
    },
    'Filipino labels and separate name lines match' => static function (): void {
        $result = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Mga Pangalan',
            'Juan Carlos',
            'Gitnang Pangalan',
            'Manuel',
            'Apelyido',
            'Dela Cruz',
            'Hulapi',
            'Jr.',
        ]), 'Juan Carlos Manuel Dela Cruz Jr.', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Filipino labels, multi-line values, compound surnames, and suffixes should match.'
        );
        privateMassIdTestAssert(
            in_array('Mga Pangalan', $result['diagnostics']['labels_detected'], true)
                && in_array('Gitnang Pangalan', $result['diagnostics']['labels_detected'], true)
                && in_array('Hulapi', $result['diagnostics']['labels_detected'], true),
            'Diagnostics should report recognized Filipino labels without exposing names.'
        );
    },
    'bilingual inline labels and suffix match' => static function (): void {
        $result = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Mga Pangalan / Given Names: Maria Angela',
            'Gitnang Pangalan / Middle Name: Soledad',
            'Apelyido / Family Name: De La Cruz',
            'Buong Pangalan / Full Name: Maria Angela Soledad De La Cruz',
            'Name Suffix / Hulapi: III',
        ]), 'Maria Angela Soledad De La Cruz III', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Composite Filipino-English labels and a separate suffix should be extracted correctly.'
        );
        privateMassIdTestAssert(
            in_array('Buong Pangalan', $result['diagnostics']['labels_detected'], true)
                && in_array('Full Name', $result['diagnostics']['labels_detected'], true),
            'Both detected full-name labels should be available in diagnostics.'
        );
    },
    'bilingual Azure key-value fields match without neighboring-text guesses' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'keyValuePairs' => [
                [
                    'key' => ['content' => 'Mga Pangalan / Given Names'],
                    'value' => ['content' => 'Ana Maria', 'confidence' => 0.99],
                    'confidence' => 0.99,
                ],
                [
                    'key' => ['content' => 'Gitnang Pangalan / Middle Name'],
                    'value' => ['content' => 'S.'],
                    'confidence' => 0.98,
                ],
                [
                    'key' => ['content' => 'Apelyido / Family Name'],
                    'value' => ['content' => 'Dela Cruz'],
                    'confidence' => 0.99,
                ],
                [
                    'key' => ['content' => 'Name Suffix / Hulapi'],
                    'value' => ['content' => 'III'],
                    'confidence' => 0.99,
                ],
            ],
            'pages' => [[
                'lines' => [
                    ['content' => 'Mga Pangalan', 'confidence' => 0.99],
                    ['content' => 'Gitnang Pangalan', 'confidence' => 0.99],
                    ['content' => 'Apelyido', 'confidence' => 0.99],
                    ['content' => 'Hulapi', 'confidence' => 0.99],
                ],
            ]],
        ], 'Ana Maria Soledad Dela Cruz III', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'PASS'
                && in_array('Mga Pangalan', $result['diagnostics']['labels_detected'], true)
                && in_array('Given Names', $result['diagnostics']['labels_detected'], true),
            'Bilingual key-value labels and a middle initial should verify without reading unrelated text.'
        );
    },
    'reliable Filipino-label mismatch fails name matching' => static function (): void {
        $result = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Mga Pangalan: Juan Miguel',
            'Gitnang Pangalan: Manuel',
            'Apelyido: Dela Cruz',
        ]), 'Juan Carlos Manuel Dela Cruz', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'FAILED',
            'A reliable name mismatch must fail even when the ID uses Filipino labels.'
        );
    },
    'labeled Filipino fallback can resolve a structured primary mismatch' => static function (): void {
        $primary = privateMassIdValidateAnalysis(
            privateMassIdTestStructuredAnalysis([
                'FirstName' => privateMassIdTestField('Janet'),
                'FullName' => privateMassIdTestField('Janet Marie Doe'),
            ]),
            'Jane Marie Doe',
            'prebuilt-idDocument'
        );
        $fallback = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Mga Pangalan: Jane',
            'Gitnang Pangalan: Marie',
            'Apelyido: Doe',
        ]), 'Jane Marie Doe', 'prebuilt-layout');
        privateMassIdTestAssert(
            $primary['status'] === 'FAILED'
                && privateMassIdShouldUseLayoutFallback($primary)
                && $fallback['status'] === 'PASS'
                && privateMassIdHasLabeledNameEvidence($fallback),
            'A complete exact name from labeled Filipino layout fields should resolve primary-model misstructuring.'
        );
    },
    'layout fallback cannot pass using unlabeled OCR text' => static function (): void {
        $fallback = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Jane Marie Doe',
        ]), 'Jane Marie Doe', 'prebuilt-layout');
        privateMassIdTestAssert(
            !privateMassIdHasLabeledNameEvidence($fallback),
            'Fallback verification requires explicitly labeled name evidence.'
        );
    },
    'unrelated adjacent fields are not treated as name values' => static function (): void {
        $result = privateMassIdValidateAnalysis(privateMassIdTestLayoutAnalysis([
            'Mga Pangalan',
            'Date of Birth: 1990-01-01',
            'Apelyido',
            'Doe',
        ]), 'Jane Doe', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED',
            'A neighboring date or unrelated field must not be used as an extracted name.'
        );
    },
    'uncertain labeled ID field requires reupload' => static function (): void {
        $analysis = [
            'pages' => [[
                'lines' => [
                    ['content' => 'Given Names', 'confidence' => 0.99],
                    ['content' => 'Alex Robert', 'confidence' => 0.5],
                    ['content' => 'Middle Name', 'confidence' => 0.99],
                    ['content' => 'Sample', 'confidence' => 0.99],
                    ['content' => 'Last Name', 'confidence' => 0.99],
                    ['content' => 'Rivera', 'confidence' => 0.99],
                ],
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Alex Robert Sample Rivera');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED',
            'Low-confidence labeled OCR must not pass name verification.'
        );
    },
    'middle-name OCR uncertainty requires reupload' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis();
        $analysis['documents'][0]['fields']['MiddleName'] = privateMassIdTestField('Uncertain', 0.5);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED',
            'Uncertain middle-name OCR must not be treated as a successful full-name match.'
        );
    },
    'unreadable fields require reupload' => static function (): void {
        $result = privateMassIdValidateAnalysis(['content' => 'unreadable'], 'Jane Marie Doe');
        privateMassIdTestAssert($result['status'] === 'REUPLOAD REQUIRED', 'Missing extracted name fields must require reupload.');
    },
    'uncertain OCR fields require reupload' => static function (): void {
        $result = privateMassIdValidateAnalysis(
            privateMassIdTestStructuredAnalysis(['FirstName' => privateMassIdTestField('Jane', 0.5)]),
            'Jane Marie Doe'
        );
        privateMassIdTestAssert($result['status'] === 'REUPLOAD REQUIRED', 'Low-confidence OCR must require reupload.');
    },
    'compound surname and multiple given names match' => static function (): void {
        $analysis = [
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Juan Carlos'),
                    'LastName' => privateMassIdTestField('Dela Cruz'),
                ],
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Juan Carlos Dela Cruz');
        privateMassIdTestAssert($result['status'] === 'PASS', 'Complete given names and a compound surname should match.');
    },
    'middle initial and compound surname match' => static function (): void {
        $analysis = [
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Maria Angela'),
                    'MiddleName' => privateMassIdTestField('S.'),
                    'LastName' => privateMassIdTestField('De La Cruz'),
                ],
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Maria Angela Soledad De La Cruz');
        privateMassIdTestAssert($result['status'] === 'PASS', 'A middle initial should match its complete middle name.');
    },
    'middle initial is consistent with full name OCR' => static function (): void {
        $analysis = [
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Maria Angela'),
                    'MiddleName' => privateMassIdTestField('S.'),
                    'LastName' => privateMassIdTestField('De La Cruz'),
                    'FullName' => privateMassIdTestField('Maria Angela Soledad De La Cruz'),
                ],
            ]],
        ];
        $result = privateMassIdValidateAnalysis($analysis, 'Maria Angela Soledad De La Cruz');
        privateMassIdTestAssert($result['status'] === 'PASS', 'A middle initial must be consistent with full-name OCR.');
    },
    'surname-first compound full name matches' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => ['FullName' => privateMassIdTestField('DELA CRUZ, JUAN CARLOS')],
            ]],
        ], 'Juan Carlos Dela Cruz');
        privateMassIdTestAssert($result['status'] === 'PASS', 'Surname-first formatting must preserve compound surnames.');
    },
    'De Leon compound surname matches in both orders' => static function (): void {
        $forward = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Maria Lourdes'),
                    'LastName' => privateMassIdTestField('De Leon'),
                ],
            ]],
        ], 'Maria Lourdes De Leon');
        $reversed = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => ['FullName' => privateMassIdTestField('De Leon, Maria Lourdes')],
            ]],
        ], 'Maria Lourdes De Leon');
        privateMassIdTestAssert(
            $forward['status'] === 'PASS' && $reversed['status'] === 'PASS',
            'The De Leon compound surname should match in given-first and surname-first forms.'
        );
    },
    'different second given name fails despite matching first and surname' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Juan Miguel'),
                    'LastName' => privateMassIdTestField('Dela Cruz'),
                ],
            ]],
        ], 'Juan Carlos Dela Cruz');
        privateMassIdTestAssert($result['status'] === 'FAILED', 'A partial first-name match must not pass verification.');
    },
    'conflicting OCR name fields require reupload' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Jane'),
                    'MiddleName' => privateMassIdTestField('Marie'),
                    'LastName' => privateMassIdTestField('Doe'),
                    'FullName' => privateMassIdTestField('Janet Marie Doe'),
                ],
            ]],
        ], 'Jane Marie Doe', 'prebuilt-idDocument');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED'
                && privateMassIdShouldUseLayoutFallback($result),
            'Contradictory primary-model name fields should be checked using labeled layout evidence.'
        );
    },
    'conflicting structured and labeled fields require reupload' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'documents' => [[
                'fields' => [
                    'FirstName' => privateMassIdTestField('Jane'),
                    'LastName' => privateMassIdTestField('Doe'),
                ],
            ]],
            'pages' => [[
                'lines' => [
                    ['content' => 'Given Names: Janet', 'confidence' => 0.99],
                    ['content' => 'Last Name: Doe', 'confidence' => 0.99],
                ],
            ]],
        ], 'Jane Doe', 'prebuilt-idDocument');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED'
                && privateMassIdShouldUseLayoutFallback($result),
            'Conflicting structured and labeled OCR evidence must not be silently ignored.'
        );
    },
    'conflicting repeated labeled fields are not fallback eligible' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'pages' => [[
                'lines' => [
                    ['content' => 'Given Names: Jane', 'confidence' => 0.99],
                    ['content' => 'Given Names: Janet', 'confidence' => 0.99],
                    ['content' => 'Last Name: Doe', 'confidence' => 0.99],
                ],
            ]],
        ], 'Jane Doe', 'prebuilt-layout');
        privateMassIdTestAssert(
            $result['status'] === 'REUPLOAD REQUIRED'
                && $result['diagnostics']['reason'] === 'conflicting_name_fields'
                && !privateMassIdShouldUseLayoutFallback($result),
            'Conflicting repeated labels must not be replaced by a fallback match.'
        );
    },
    'unrelated OCR text cannot establish a name match' => static function (): void {
        $result = privateMassIdValidateAnalysis([
            'pages' => [[
                'lines' => [['content' => 'Jane Marie Doe', 'confidence' => 0.99]],
            ]],
        ], 'Jane Marie Doe', 'prebuilt-idDocument');
        privateMassIdTestAssert($result['status'] === 'REUPLOAD REQUIRED', 'Unlabeled document text is not reliable name evidence.');
        privateMassIdTestAssert(privateMassIdShouldUseLayoutFallback($result), 'Missing labeled name fields should trigger layout fallback.');
    },
    'diagnostics expose metadata without extracted personal data' => static function (): void {
        $result = privateMassIdValidateAnalysis(
            privateMassIdTestStructuredAnalysis(),
            'Jane Marie Doe',
            'prebuilt-idDocument'
        );
        $diagnostics = json_encode($result['diagnostics']);
        privateMassIdTestAssert(
            $result['diagnostics']['model'] === 'prebuilt-idDocument'
                && !str_contains((string) $diagnostics, 'Jane')
                && !str_contains((string) $diagnostics, 'Doe'),
            'Diagnostics should include model metadata but not extracted or registered names.'
        );
    },
    'evidence binds user stage file and account' => static function (): void {
        $stage = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $fileHash = hash('sha256', 'synthetic-id-file');
        $identityHash = privateMassIdIdentityHash('Jane Marie Doe');
        $evidence = [
            'user_id' => 17,
            'stage_id' => $stage,
            'file_hash' => $fileHash,
            'identity_hash' => $identityHash,
            'status' => 'PASS',
            'expires_at' => time() + 60,
        ];
        privateMassIdTestAssert(
            privateMassIdEvidenceIsValid($evidence, 17, $stage, $fileHash, $identityHash),
            'Matching evidence should be accepted.'
        );
        privateMassIdTestAssert(
            !privateMassIdEvidenceIsValid($evidence, 18, $stage, $fileHash, $identityHash)
                && !privateMassIdEvidenceIsValid($evidence, 17, $stage, hash('sha256', 'replacement'), $identityHash)
                && !privateMassIdEvidenceIsValid($evidence, 17, $stage, $fileHash, privateMassIdIdentityHash('Other Name')),
            'Evidence must not be reusable across account, file, or identity changes.'
        );
        $evidence['status'] = 'REUPLOAD REQUIRED';
        privateMassIdTestAssert(
            !privateMassIdEvidenceIsValid($evidence, 17, $stage, $fileHash, $identityHash)
                && !privateMassIdEvidenceIsValid([], 17, $stage, $fileHash, $identityHash),
            'Missing or non-passing OCR evidence must fail closed.'
        );
    },
    'valid ID remains required' => static function (): void {
        $requirements = getDocumentRequirements('Private Mass');
        $validId = array_values(array_filter(
            $requirements,
            static fn(array $requirement): bool => ($requirement['type'] ?? '') === 'valid_id'
        ));
        privateMassIdTestAssert(
            count($validId) === 1 && !empty($validId[0]['required']),
            'The existing mandatory valid ID requirement must remain enabled.'
        );
    },
    'approval and payment transitions are controlled' => static function (): void {
        privateMassIdTestAssert(
            !isAllowedPrivateMassReservationTransition('Under Review', 'Approved', true),
            'Administrators must not manually approve Private Mass reservations.'
        );
        privateMassIdTestAssert(
            !isAllowedPrivateMassReservationTransition('Approved', 'Paid', false)
                && isAllowedPrivateMassReservationTransition('Approved', 'Paid', true),
            'Only an administrator can confirm payment for an approved reservation.'
        );
        privateMassIdTestAssert(
            !isAllowedPrivateMassReservationTransition('Approved', 'Completed', true)
                && isAllowedPrivateMassReservationTransition('Paid', 'Completed', true),
            'A Private Mass reservation can be completed only after payment.'
        );
    },
];

$passed = 0;
foreach ($tests as $name => $test) {
    $test();
    $passed++;
    echo "PASS: {$name}", PHP_EOL;
}
echo "RESULT: {$passed} passed, 0 failed", PHP_EOL;

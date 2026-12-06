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
            'Jane Marie Doe'
        );
        privateMassIdTestAssert($result['status'] === 'FAILED', 'A different first name must fail.');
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
        ], 'Jane Marie Doe');
        privateMassIdTestAssert($result['status'] === 'FAILED', 'Matching tokens in an unrelated order must not pass.');
    },
    'middle name differences do not block given and surname match' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis([
            'MiddleName' => privateMassIdTestField('Different'),
        ]);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Only the given name and surname should determine ID verification.'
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
    'suffix differences do not block given and surname match' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis([
            'Suffix' => privateMassIdTestField('Jr.'),
        ]);
        privateMassIdTestAssert(
            privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe Sr')['status'] === 'PASS',
            'Given name and surname should pass regardless of suffix.'
        );
    },
    'missing middle name does not block given and surname match' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis();
        unset($analysis['documents'][0]['fields']['MiddleName']);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'A matching given name and surname should pass when middle-name OCR is missing.'
        );
    },
    'middle name can be confirmed from a clear OCR line' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis();
        unset($analysis['documents'][0]['fields']['MiddleName']);
        $analysis['pages'] = [[
            'lines' => [['content' => 'DOE, JANE M.', 'confidence' => 0.96]],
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
    'middle-name OCR uncertainty does not block given and surname match' => static function (): void {
        $analysis = privateMassIdTestStructuredAnalysis();
        $analysis['documents'][0]['fields']['MiddleName'] = privateMassIdTestField('Uncertain', 0.5);
        $result = privateMassIdValidateAnalysis($analysis, 'Jane Marie Doe');
        privateMassIdTestAssert(
            $result['status'] === 'PASS',
            'Middle-name confidence must not affect given-name and surname matching.'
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

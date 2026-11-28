<?php

namespace Tests\Unit;

use App\Services\Firebase\FirebaseAuthService;
use App\Services\Firebase\FirestoreService;
use PHPUnit\Framework\TestCase;

class FirebasePayloadEncodingTest extends TestCase
{
    public function test_firestore_field_encoding_and_decoding_roundtrip(): void
    {
        $service = new FirestoreService(new FirebaseAuthService());

        $input = [
            'invoice_number' => 'INV-20261129-0001',
            'total_amount' => 150.75,
            'quantity' => 5,
            'is_paid' => true,
            'notes' => null,
            'tags' => ['rx', 'otc'],
            'meta' => ['terminal' => 'POS-01'],
        ];

        $encoded = $service->encodeFields($input);
        $decoded = $service->decodeFields($encoded);

        $this->assertSame($input['invoice_number'], $decoded['invoice_number']);
        $this->assertSame($input['total_amount'], $decoded['total_amount']);
        $this->assertSame($input['quantity'], $decoded['quantity']);
        $this->assertSame($input['is_paid'], $decoded['is_paid']);
        $this->assertNull($decoded['notes']);
        $this->assertSame($input['tags'], $decoded['tags']);
        $this->assertSame($input['meta'], $decoded['meta']);
    }
}


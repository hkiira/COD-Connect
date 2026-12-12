<?php

namespace Tests\Unit;

use App\Services\OrderImportService;
use PHPUnit\Framework\TestCase;

class OrderImportServiceTest extends TestCase
{
    public function test_tiktok_arabic_and_english_headers_are_detected(): void
    {
        $service = new OrderImportService();
        $headers = [
            'lead_id',
            'created_time',
            'الاسم',
            'العنوان',
            'المدينة',
            'رقم الهاتف',
            'إختر القياس الذي تريد',
            'إختر اللون الذي تريد',
            'campaign_name',
        ];

        $mapping = $service->detectMapping($headers);

        $this->assertSame(0, $mapping['external_id']);
        $this->assertSame(1, $mapping['lead_date']);
        $this->assertSame(2, $mapping['name']);
        $this->assertSame(3, $mapping['address']);
        $this->assertSame(4, $mapping['city']);
        $this->assertSame(5, $mapping['phone']);
        $this->assertSame(6, $mapping['requested_size']);
        $this->assertSame(7, $mapping['requested_color']);
        $this->assertSame(8, $mapping['campaign_name']);
    }

    public function test_manual_mapping_is_sanitized_without_accepting_unknown_columns(): void
    {
        $service = new OrderImportService();

        $mapping = $service->sanitizeMapping([
            'name' => 2,
            'phone' => 99,
            'city' => 'not-an-index',
            'unknown_field' => 1,
        ], 4);

        $this->assertSame(2, $mapping['name']);
        $this->assertNull($mapping['phone']);
        $this->assertNull($mapping['city']);
        $this->assertArrayNotHasKey('unknown_field', $mapping);
    }
}

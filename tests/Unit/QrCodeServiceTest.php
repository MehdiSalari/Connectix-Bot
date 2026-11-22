<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Telegram\QrCodeService;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class QrCodeServiceTest extends TestCase
{
    public function test_it_generates_a_png_without_external_services_or_gd(): void
    {
        $png = QrCodeService::toPng('https://subscription.example/user-token');

        $this->assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $this->assertSame('IHDR', substr($png, 12, 4));
        $this->assertSame('IEND', substr($png, -8, 4));
    }

    public function test_it_accepts_the_v8_maximum_payload_and_rejects_longer_payloads(): void
    {
        $matrix = QrCodeService::encode(str_repeat('a', QrCodeService::maxBytes()));

        $this->assertCount(57, $matrix);
        $this->assertCount(57, $matrix[0]);

        $this->expectException(RuntimeException::class);
        QrCodeService::encode(str_repeat('a', QrCodeService::maxBytes() + 1));
    }

    public function test_it_rejects_an_empty_payload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        QrCodeService::encode('');
    }
}

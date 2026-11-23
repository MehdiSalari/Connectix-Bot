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

    public function test_it_selects_qr_versions_using_utf8_byte_length_not_character_count(): void
    {
        // Version 1-L carries 17 bytes. Nine two-byte characters therefore
        // require version 2 even though the string contains only nine chars.
        $matrix = QrCodeService::encode(str_repeat('é', 9));

        $this->assertCount(25, $matrix);
        $this->assertCount(25, $matrix[0]);
    }

    public function test_png_rendering_keeps_the_v8_one_bit_grayscale_and_four_module_quiet_zone(): void
    {
        $png = QrCodeService::toPng('hello');
        $header = unpack('Nwidth/Nheight/CbitDepth/CcolorType/Ccompression/Cfilter/Cinterlace', substr($png, 16, 13));

        $this->assertSame(232, $header['width']); // (21 modules + 8 quiet modules) * 8px
        $this->assertSame(232, $header['height']);
        $this->assertSame(1, $header['bitDepth']);
        $this->assertSame(0, $header['colorType']); // grayscale
        $this->assertSame(0, $header['compression']);
        $this->assertSame(0, $header['filter']);
        $this->assertSame(0, $header['interlace']);
    }

    public function test_it_rejects_an_empty_payload(): void
    {
        $this->expectException(InvalidArgumentException::class);
        QrCodeService::encode('');
    }
}

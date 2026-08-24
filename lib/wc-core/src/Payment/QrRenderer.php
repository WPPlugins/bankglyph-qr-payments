<?php

declare(strict_types=1);

namespace Shaim\BankwireQr\WcCore\Payment;

use Shaim\BankwireQr\chillerlan\QRCode\Common\EccLevel;
use Shaim\BankwireQr\chillerlan\QRCode\Common\Version;
use Shaim\BankwireQr\chillerlan\QRCode\Output\QROutputInterface;
use Shaim\BankwireQr\chillerlan\QRCode\QRCode;
use Shaim\BankwireQr\chillerlan\QRCode\QROptions;
use Throwable;

/**
 * Renders any payload (e.g. a SPAYD string) to an inline QR image.
 *
 * Wraps chillerlan/php-qrcode so callers stay decoupled from the library. If
 * the dependency is missing the methods return an empty string and the caller
 * shows a textual fallback rather than fatalling.
 */
final class QrRenderer
{
    public static function isAvailable(): bool
    {
        return class_exists(QRCode::class);
    }

    /** Inline SVG markup (no GD/Imagick needed). Empty string if unavailable. */
    public static function svg(string $payload, int $scale = 5): string
    {
        if (!self::isAvailable()) {
            return '';
        }

        try {
            // svgViewBoxSize NIKDY nenastavovat na 0: chillerlan dela `?? moduleCount`,
            // 0 neni null -> viewBox="0 0 0 0" a prohlizec QR nevykresli vubec.
            $options = new QROptions([
                'version'      => Version::AUTO,
                'outputType'   => QROutputInterface::MARKUP_SVG,
                'eccLevel'     => EccLevel::M,
                'scale'        => $scale,
                'outputBase64' => false,
            ]);

            return (new QRCode($options))->render($payload);
        } catch (Throwable $e) {
            return '';
        }
    }

    /** Base64 PNG data URI for contexts that strip inline SVG (some email clients). */
    public static function pngDataUri(string $payload, int $scale = 6): string
    {
        if (!self::isAvailable()) {
            return '';
        }

        try {
            $options = new QROptions([
                'outputType'   => QROutputInterface::GDIMAGE_PNG,
                'eccLevel'     => EccLevel::M,
                'scale'        => $scale,
                'outputBase64' => true,
            ]);

            return (new QRCode($options))->render($payload);
        } catch (Throwable $e) {
            return '';
        }
    }
}

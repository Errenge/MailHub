<?php

declare(strict_types=1);

namespace App\Security;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Renders the TOTP provisioning URI locally as an SVG data URI (no external
 * QR service, so the shared secret never leaves the application).
 */
final readonly class TotpQrCodeRenderer
{
    public function renderDataUri(string $provisioningUri): string
    {
        $renderer = new ImageRenderer(new RendererStyle(260, 2), new SvgImageBackEnd());
        $svg = (new Writer($renderer))->writeString($provisioningUri);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}

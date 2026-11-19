<?php
/**
 * Shared print naming rules for Darkroom.
 * The cart keeps normal product keys (5x7/8x10); Santa metadata changes only
 * the basename written to the printer spool.
 */
function acp_darkroom_product_code(string $productCode, string $orientation, string $variant = 'normal'): string
{
    $productCode = trim($productCode);
    $orientation = strtoupper($orientation) === 'H' ? 'H' : 'V';
    $variant = strtolower(trim($variant));

    if ($variant === 'composite' && $productCode === '8x10') {
        return '8x10VCS';
    }

    if ($variant === 'santa' && in_array($productCode, ['5x7', '8x10'], true)) {
        return $productCode . 'VS';
    }

    return $productCode . $orientation;
}

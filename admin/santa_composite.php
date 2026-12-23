<?php
function acp_composite_santa_green_screen($foreground, $background): void {
    $width = imagesx($foreground);
    $height = imagesy($foreground);
    $backgroundWidth = imagesx($background);
    $backgroundHeight = imagesy($background);
    if ($width < 1 || $height < 1 || $backgroundWidth < 1 || $backgroundHeight < 1) return;

    $canvasRatio = $width / $height;
    $backgroundRatio = $backgroundWidth / $backgroundHeight;
    if ($backgroundRatio > $canvasRatio) {
        $sourceWidth = (int)round($backgroundHeight * $canvasRatio);
        $sourceX = (int)floor(($backgroundWidth - $sourceWidth) / 2);
        $sourceY = 0;
        $sourceHeight = $backgroundHeight;
    } else {
        $sourceWidth = $backgroundWidth;
        $sourceX = 0;
        $sourceHeight = (int)round($backgroundWidth / $canvasRatio);
        $sourceY = (int)floor(($backgroundHeight - $sourceHeight) / 2);
    }

    $backgroundCanvas = imagecreatetruecolor($width, $height);
    imagecopyresampled(
        $backgroundCanvas,
        $background,
        0,
        0,
        $sourceX,
        $sourceY,
        $width,
        $height,
        $sourceWidth,
        $sourceHeight
    );

    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $sourceColor = imagecolorat($foreground, $x, $y);
            $red = ($sourceColor >> 16) & 0xFF;
            $green = ($sourceColor >> 8) & 0xFF;
            $blue = $sourceColor & 0xFF;
            $dominance = $green - max($red, $blue);
            if ($green < 55 || $dominance < 14 || $green < $red * 1.10 || $green < $blue * 1.08) continue;
            $blend = min(1.0, max(0.0, ($dominance - 10) / 42));
            if ($blend <= 0) continue;

            $backgroundColor = imagecolorat($backgroundCanvas, $x, $y);
            $backgroundRed = ($backgroundColor >> 16) & 0xFF;
            $backgroundGreen = ($backgroundColor >> 8) & 0xFF;
            $backgroundBlue = $backgroundColor & 0xFF;
            $outRed = (int)round($red * (1 - $blend) + $backgroundRed * $blend);
            $outGreen = (int)round($green * (1 - $blend) + $backgroundGreen * $blend);
            $outBlue = (int)round($blue * (1 - $blend) + $backgroundBlue * $blend);
            imagesetpixel($foreground, $x, $y, ($outRed << 16) | ($outGreen << 8) | $outBlue);
        }
    }

    imagedestroy($backgroundCanvas);
}
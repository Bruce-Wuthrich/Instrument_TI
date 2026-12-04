<?php

declare(strict_types=1);

/**
 * Génère les images de remplacement des fixtures (GD uniquement, aucun téléchargement).
 *
 * Usage : docker compose exec php php fixtures/generate-images.php
 * Produit fixtures/images/{slug-sous-categorie}-{1..3}.jpg (dégradé sobre + nom de la catégorie).
 * Les fichiers générés sont versionnés : ce script ne sert qu'à les régénérer.
 */

$categories = [
    'violons' => 'Violons',
    'archets-violon' => 'Archets de violon',
    'cordes-violon' => 'Cordes de violon',
    'etuis-violon' => 'Étuis de violon',
    'accessoires-violon' => 'Accessoires pour violon',
    'violoncelles' => 'Violoncelles',
    'archets-violoncelle' => 'Archets de violoncelle',
    'cordes-violoncelle' => 'Cordes de violoncelle',
    'etuis-violoncelle' => 'Housses et étuis de violoncelle',
    'accessoires-violoncelle' => 'Accessoires pour violoncelle',
    'colophanes' => 'Colophanes',
    'entretien-nettoyage' => 'Entretien et nettoyage',
    'accordeurs-metronomes' => 'Accordeurs et métronomes',
];

// Teintes bois chaleureuses, une par vue.
$palettes = [
    [[92, 58, 36], [176, 124, 78]],
    [[60, 42, 34], [140, 98, 70]],
    [[112, 70, 40], [204, 160, 108]],
];

$width = 640;
$height = 480;
$dir = __DIR__.'/images';

/** Écrit un texte centré avec la police GD intégrée, agrandi par copie redimensionnée. */
function drawCenteredText(GdImage $image, string $text, int $y, int $scale, int $width): void
{
    $latin = mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    $font = 5;
    $w = imagefontwidth($font) * strlen($latin);
    $h = imagefontheight($font);
    $layer = imagecreatetruecolor($w, $h);
    $key = imagecolorallocate($layer, 255, 0, 255);
    imagefill($layer, 0, 0, $key);
    imagecolortransparent($layer, $key);
    imagestring($layer, $font, 0, 0, $latin, imagecolorallocate($layer, 250, 244, 232));
    $dw = $w * $scale;
    imagecopyresized($image, $layer, (int) (($width - $dw) / 2), $y, 0, 0, $dw, $h * $scale, $w, $h);
}

foreach ($categories as $slug => $name) {
    foreach ($palettes as $index => [$from, $to]) {
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; ++$y) {
            $ratio = $y / ($height - 1);
            $color = imagecolorallocate(
                $image,
                (int) ($from[0] + ($to[0] - $from[0]) * $ratio),
                (int) ($from[1] + ($to[1] - $from[1]) * $ratio),
                (int) ($from[2] + ($to[2] - $from[2]) * $ratio),
            );
            imageline($image, 0, $y, $width, $y, $color);
        }
        $scale = strlen($name) > 22 ? 2 : 3;
        drawCenteredText($image, $name, 170, $scale, $width);
        drawCenteredText($image, sprintf('Vue %d', $index + 1), 280, 2, $width);
        imagejpeg($image, sprintf('%s/%s-%d.jpg', $dir, $slug, $index + 1), 85);
    }
}

echo count($categories) * count($palettes)." images générées dans fixtures/images/\n";

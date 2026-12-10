<?php

declare(strict_types=1);

namespace App\Story;

use App\Factory\ProductFactory;
use Zenstruck\Foundry\Story;

/**
 * Catalogue de démo : 52 produits répartis dans les 13 sous-catégories (4 par sous-catégorie),
 * chacun avec 1 à 3 images. Montants en centimes (`int`). Chaque produit est mémorisé dans le
 * pool « products » (`ProductStory::getPool('products')`).
 */
final class ProductStory extends Story
{
    /**
     * Ligne : [nom, description, prix en centimes, stock, luthier, année, provenance, certificat, rare].
     *
     * @return array<string, list<array{0: string, 1: string, 2: int, 3: int, 4: ?string, 5: ?int, 6: ?string, 7: bool, 8: bool}>>
     */
    private static function catalogue(): array
    {
        return [
            'violons' => [
                ['Violon d\'étude 4/4 Mirecourt', 'Violon d\'étude en épicéa et érable, monté de cordes synthétiques. Idéal pour les premières années.', 32_000, 14, 'Atelier Lambert-Rousseau', 2019, 'Mirecourt, France', false, false],
                ['Violon d\'orchestre « Cantabile »', 'Instrument de série supérieure, vernis à l\'huile, sonorité ronde et projection soignée.', 128_000, 6, 'Antoine Delcourt', 2016, 'Mirecourt, France', false, false],
                ['Violon de concert Matteo Ruggeri', 'Violon de luthier fait main, table d\'épicéa de montagne, vernis ambré à l\'ancienne.', 890_000, 2, 'Matteo Ruggeri', 2021, 'Crémone, Italie', true, false],
                ['Violon ancien école crémonaise, 1742', 'Rare violon du XVIIIe siècle, vernis d\'origine partiellement conservé, expertisé et accompagné de son certificat d\'authenticité.', 4_850_000, 1, 'Giovanni Battista Ferrante', 1742, 'Crémone, Italie', true, true],
            ],
            'archets-violon' => [
                ['Archet de violon en fibre de carbone', 'Archet robuste et stable, crins de cheval blancs, idéal pour les élèves.', 8_900, 25, null, 2022, 'Atelier partenaire, Allemagne', false, false],
                ['Archet de violon pernambouc', 'Baguette en pernambouc octogonale, hausse en ébène et maillechort.', 46_000, 9, 'Antoine Delcourt', 2018, 'Mirecourt, France', false, false],
                ['Archet de violon argent et imitation écaille', 'Archet de soliste, hausse en imitation écaille montée argent, équilibre remarquable.', 215_000, 3, 'Heinrich Vogler', 2010, 'Markneukirchen, Allemagne', true, false],
                ['Archet de violon d\'époque, vers 1880', 'Archet français de l\'école de Mirecourt, pernambouc à la belle flamme, certificat d\'expert.', 680_000, 1, 'Jean-Baptiste Maréchal', 1880, 'Mirecourt, France', true, true],
            ],
            'cordes-violon' => [
                ['Jeu de cordes de violon, boyau filé', 'Jeu complet mi-la-ré-sol, timbre chaud et profond.', 6_800, 40, null, null, null, false, false],
                ['Jeu de cordes de violon synthétiques', 'Cordes stables à l\'accord, sonorité proche du boyau.', 4_900, 55, null, null, null, false, false],
                ['Corde de mi en acier, tension moyenne', 'Corde de mi brillante, réponse rapide.', 1_200, 80, null, null, null, false, false],
                ['Jeu de cordes de violon, tension forte', 'Pour instruments puissants, projection accrue.', 7_500, 30, null, null, null, false, false],
            ],
            'etuis-violon' => [
                ['Étui de violon rectangulaire 4/4', 'Étui rigide en mousse thermoformée, deux porte-archets, hygromètre.', 14_500, 18, null, null, null, false, false],
                ['Étui de violon contour', 'Étui léger en forme de violon, dos réglable en sac à dos.', 22_000, 11, null, null, null, false, false],
                ['Étui de violon en bois gainé', 'Étui de luthier en contreplaqué gainé cuir, doublure velours.', 48_000, 4, 'Atelier Lambert-Rousseau', null, 'Mirecourt, France', false, false],
                ['Housse souple pour violon', 'Housse matelassée avec bretelles.', 5_900, 35, null, null, null, false, false],
            ],
            'accessoires-violon' => [
                ['Mentonnière en ébène', 'Mentonnière en ébène poli, modèle Guarneri.', 3_400, 30, null, null, null, false, false],
                ['Cale-épaule réglable', 'Cale-épaule ergonomique, hauteur ajustable.', 2_900, 45, null, null, null, false, false],
                ['Sourdine en caoutchouc', 'Sourdine d\'étude pour travailler discrètement.', 800, 90, null, null, null, false, false],
                ['Chevalet de violon en érable de Mirecourt', 'Chevalet taillé à la main, prêt à adapter.', 2_200, 20, 'Atelier Lambert-Rousseau', null, 'Mirecourt, France', false, false],
            ],
            'violoncelles' => [
                ['Violoncelle d\'étude 4/4', 'Violoncelle d\'étude en érable et épicéa, monté avec chevalet réglé.', 85_000, 7, 'Atelier Lambert-Rousseau', 2020, 'Mirecourt, France', false, false],
                ['Violoncelle d\'orchestre « Grave »', 'Instrument de série supérieure, voix sombre et chaleureuse.', 340_000, 4, 'Heinrich Vogler', 2015, 'Markneukirchen, Allemagne', false, false],
                ['Violoncelle de luthier Élise Hartmann', 'Violoncelle fait main, vernis à l\'huile, grande profondeur de timbre.', 1_450_000, 2, 'Élise Hartmann', 2019, 'Mittenwald, Allemagne', true, false],
                ['Violoncelle ancien, école de Venise, vers 1760', 'Pièce de collection d\'une grande rareté, histoire documentée, certificat et expertise inclus.', 9_800_000, 1, 'Domenico Albrizzi (attribué)', 1760, 'Venise, Italie', true, true],
            ],
            'archets-violoncelle' => [
                ['Archet de violoncelle en fibre de carbone', 'Archet solide, très bon rapport qualité-prix.', 12_900, 16, null, 2022, 'Atelier partenaire, Allemagne', false, false],
                ['Archet de violoncelle pernambouc', 'Baguette ronde en pernambouc, hausse ébène.', 58_000, 6, 'Antoine Delcourt', 2017, 'Mirecourt, France', false, false],
                ['Archet de violoncelle de maître', 'Archet de soliste, équilibre précis, hausse argent.', 240_000, 2, 'Heinrich Vogler', 2008, 'Markneukirchen, Allemagne', true, false],
                ['Archet de violoncelle, vers 1900', 'Archet français ancien, pernambouc de grande qualité, certificat d\'expert.', 520_000, 1, 'Jean-Baptiste Maréchal', 1900, 'Paris, France', true, true],
            ],
            'cordes-violoncelle' => [
                ['Jeu de cordes de violoncelle, métal filé', 'Jeu complet la-ré-sol-do, son puissant.', 14_500, 22, null, null, null, false, false],
                ['Jeu de cordes de violoncelle synthétiques', 'Cordes souples à timbre chaleureux.', 17_800, 15, null, null, null, false, false],
                ['Corde de do, tension moyenne', 'Corde de do à la réponse profonde.', 4_900, 30, null, null, null, false, false],
                ['Jeu de cordes de violoncelle, boyau', 'Cordes en boyau nu, sonorité baroque.', 26_000, 8, null, null, null, false, false],
            ],
            'etuis-violoncelle' => [
                ['Housse de violoncelle rembourrée', 'Housse matelassée 4/4, poches pour archet et partitions.', 9_500, 20, null, null, null, false, false],
                ['Étui rigide de violoncelle en composite', 'Étui léger et résistant, roulettes intégrées.', 79_000, 6, null, null, null, false, false],
                ['Housse de violoncelle 3/4', 'Housse d\'étude pour jeunes violoncellistes.', 7_900, 12, null, null, null, false, false],
                ['Étui de violoncelle en bois', 'Étui de luthier, doublure velours, serrures laiton.', 135_000, 2, 'Atelier Lambert-Rousseau', null, 'Mirecourt, France', false, false],
            ],
            'accessoires-violoncelle' => [
                ['Pique de violoncelle en carbone', 'Pique réglable, pointe en acier trempé.', 6_500, 18, null, null, null, false, false],
                ['Support de pique antidérapant', 'Rondelle antidérapante pour tous parquets.', 1_900, 50, null, null, null, false, false],
                ['Chevalet de violoncelle', 'Chevalet en érable taillé à la main.', 4_800, 14, 'Atelier Lambert-Rousseau', null, 'Mirecourt, France', false, false],
                ['Sourdine de violoncelle en caoutchouc', 'Sourdine d\'étude.', 1_400, 40, null, null, null, false, false],
            ],
            'colophanes' => [
                ['Colophane claire pour violon', 'Colophane résine pure, adhérence souple.', 1_100, 60, null, null, null, false, false],
                ['Colophane sombre pour violoncelle', 'Colophane tendre pour cordes graves.', 1_300, 45, null, null, null, false, false],
                ['Colophane de luxe en coffret bois', 'Résine d\'altitude, coffret en érable.', 4_500, 12, 'Atelier Lambert-Rousseau', null, 'Mirecourt, France', false, false],
                ['Colophane hypoallergénique', 'Sans poussière, pour pratiquants sensibles.', 1_600, 35, null, null, null, false, false],
            ],
            'entretien-nettoyage' => [
                ['Kit d\'entretien du vernis', 'Nettoyant et polish doux pour instruments à vernis.', 2_400, 28, null, null, null, false, false],
                ['Chiffon microfibre pour cordes et caisse', 'Lot de deux chiffons microfibre.', 700, 100, null, null, null, false, false],
                ['Huile de maintien pour touche en ébène', 'Flacon de 30 ml, protège le bois.', 1_500, 33, null, null, null, false, false],
                ['Hygromètre et humidificateur d\'étui', 'Garde un taux d\'humidité stable.', 1_800, 41, null, null, null, false, false],
            ],
            'accordeurs-metronomes' => [
                ['Accordeur à pince chromatique', 'Accordeur à pince, écran rétroéclairé.', 1_900, 50, null, null, null, false, false],
                ['Métronome mécanique en bois', 'Métronome à pyramide, finition noyer.', 5_500, 10, null, null, null, false, false],
                ['Métronome numérique de poche', 'Compact, de 30 à 250 bpm.', 2_200, 38, null, null, null, false, false],
                ['Accordeur-métronome combiné', 'Deux fonctions en un seul appareil.', 3_400, 27, null, null, null, false, false],
            ],
        ];
    }

    public function build(): void
    {
        CategoryStory::load();

        // Traductions de démo (en, es, nl), indexées par nom français : voir `data/catalogue_translations.php` (ADR 0006 § 9).
        /** @var array{products: array<string, array<string, array{name: string, description: string, provenance?: string}>>} $data */
        $data = require __DIR__.'/data/catalogue_translations.php';
        $translations = $data['products'];

        foreach (self::catalogue() as $slug => $rows) {
            foreach ($rows as $index => [$name, $description, $price, $stock, $maker, $year, $provenance, $certificate, $rare]) {
                $product = ProductFactory::createOne([
                    'name' => $name,
                    'description' => $description,
                    'priceInCents' => $price,
                    'stock' => $stock,
                    'category' => CategoryStory::get($slug),
                    'makerName' => $maker,
                    'yearMade' => $year,
                    'provenance' => $provenance,
                    'hasCertificate' => $certificate,
                    'isRare' => $rare,
                    'imagesCount' => 1 + ($index % 3),
                    'imageSlug' => $slug,
                    'translations' => $translations[$name] ?? [],
                ]);
                $this->addToPool('products', $product);
            }
        }
    }
}

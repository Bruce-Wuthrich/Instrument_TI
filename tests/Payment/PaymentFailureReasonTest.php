<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\I18n\Locales;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Liste blanche des motifs de paiement (audit B2, ADR 0010) : aucune chaîne libre n'atteint le traducteur. */
final class PaymentFailureReasonTest extends KernelTestCase
{
    /** @return iterable<string, array{PaymentFailureReason, string}> */
    public static function motifs(): iterable
    {
        foreach (PaymentFailureReason::cases() as $motif) {
            foreach (Locales::SUPPORTED as $locale) {
                yield $motif->value.' en '.$locale => [$motif, $locale];
            }
        }
    }

    #[DataProvider('motifs')]
    public function testChaqueMotifAUneCleTraduiteDansLesQuatreLangues(PaymentFailureReason $motif, string $locale): void
    {
        $traducteur = self::getContainer()->get(TranslatorInterface::class);
        $cle = $motif->translationKey();

        $texte = (new TranslatableMessage($cle))->trans($traducteur, $locale);

        self::assertNotSame($cle, $texte, sprintf('La clé « %s » doit exister en « %s ».', $cle, $locale));
        self::assertNotSame('', trim($texte));
    }

    public function testLesCleDeTraductionSontDistinctesEtDansLeDomainePaiement(): void
    {
        $cles = array_map(static fn (PaymentFailureReason $m): string => $m->translationKey(), PaymentFailureReason::cases());

        self::assertCount(5, PaymentFailureReason::cases(), 'Liste blanche : 5 motifs exactement.');
        self::assertCount(5, array_unique($cles), 'Deux motifs ne doivent jamais partager la même clé.');
        foreach ($cles as $cle) {
            self::assertStringStartsWith('payment.', $cle);
        }
    }

    public function testLesValeursSontLesChainesDeLaListeBlanche(): void
    {
        self::assertSame(
            ['declined', 'declined_generic', 'too_late', 'amount_too_high', 'provider_unavailable'],
            array_map(static fn (PaymentFailureReason $m): string => $m->value, PaymentFailureReason::cases()),
        );
        self::assertNull(PaymentFailureReason::tryFrom('Paiement refusé : fonds insuffisants.'), 'Un texte libre n\'est pas un motif.');
        self::assertNull(PaymentFailureReason::tryFrom('payment.declined'), 'Une clé de traduction n\'est pas un motif.');
    }

    public function testPaymentResultFailureRefuseUneChaineLibre(): void
    {
        $this->expectException(\TypeError::class);

        /** @phpstan-ignore-next-line argument.type : volontairement faux, c'est ce que le test vérifie */
        PaymentResult::failure('Motif libre venant d\'une passerelle');
    }

    public function testLeParametreDeFailureEstTypeParLEnum(): void
    {
        $parametre = (new \ReflectionMethod(PaymentResult::class, 'failure'))->getParameters()[0];

        self::assertSame(PaymentFailureReason::class, (string) $parametre->getType());
    }

    public function testLeMotifDUnEchecEstToujoursUnCasDeLEnum(): void
    {
        foreach (PaymentFailureReason::cases() as $motif) {
            self::assertSame($motif, PaymentResult::failure($motif)->reason);
        }
    }
}

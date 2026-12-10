<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Order;
use App\Payment\FakePaymentGateway;
use App\Payment\PaymentResult;
use App\Payment\PaymentStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class FakePaymentGatewayTest extends TestCase
{
    private function passerelle(): FakePaymentGateway
    {
        return new FakePaymentGateway($this->createStub(UrlGeneratorInterface::class));
    }

    private function commande(): Order
    {
        return (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor();
    }

    public function testIssueSuccesDonneUnSuccesAvecReferencePrefixee(): void
    {
        $r = $this->passerelle()->confirm($this->commande(), 'succes');

        self::assertSame(PaymentStatus::Succeeded, $r->status);
        self::assertMatchesRegularExpression('/^FAKE-[0-9A-F]{16}$/', (string) $r->reference, 'La référence doit être FAKE- suivie de 16 caractères hexadécimaux.');
        self::assertNull($r->reason);
    }

    public function testIssueEchecDonneUnEchecAvecMotif(): void
    {
        $r = $this->passerelle()->confirm($this->commande(), 'echec');

        self::assertSame(PaymentStatus::Failed, $r->status);
        // Le motif est désormais une clé de traduction (catalogue `messages`).
        self::assertSame('payment.declined', $r->reason);
        self::assertNull($r->reference);
    }

    public function testIssueAbandonDonneUnAbandon(): void
    {
        $r = $this->passerelle()->confirm($this->commande(), 'abandon');

        self::assertSame(PaymentStatus::Cancelled, $r->status);
        self::assertNull($r->reference);
    }

    public function testIssueInconnueEstTraiteeCommeUnEchecEtJamaisCommeUnSucces(): void
    {
        foreach (['', 'SUCCES', 'ok', 'success', '../succes'] as $issue) {
            self::assertSame(PaymentStatus::Failed, $this->passerelle()->confirm($this->commande(), $issue)->status, sprintf('L\'issue « %s » ne doit jamais valider un paiement.', $issue));
        }
    }

    public function testLesReferencesSontUniques(): void
    {
        $refs = [];
        for ($i = 0; $i < 200; ++$i) {
            $refs[] = $this->passerelle()->confirm($this->commande(), 'succes')->reference;
        }

        self::assertCount(200, array_unique($refs), 'Chaque paiement doit recevoir une référence distincte.');
    }

    public function testPaymentResultFabriques(): void
    {
        $ok = PaymentResult::success('REF-1');
        $ko = PaymentResult::failure('Refusé');
        $ab = PaymentResult::cancelled();

        self::assertSame([PaymentStatus::Succeeded, 'REF-1', null], [$ok->status, $ok->reference, $ok->reason]);
        self::assertSame([PaymentStatus::Failed, null, 'Refusé'], [$ko->status, $ko->reference, $ko->reason]);
        self::assertSame([PaymentStatus::Cancelled, null, null], [$ab->status, $ab->reference, $ab->reason]);
    }
}

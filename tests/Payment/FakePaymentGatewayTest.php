<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Embeddable\PostalAddress;
use App\Entity\Order;
use App\Entity\User;
use App\Payment\FakePaymentGateway;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentProvider;
use App\Payment\PaymentResult;
use App\Payment\PaymentStatus;
use App\Payment\RefundStatus;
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
        self::assertSame(PaymentFailureReason::Declined, $r->reason);
        self::assertSame('payment.declined', $r->reason->translationKey());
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
        $ko = PaymentResult::failure(PaymentFailureReason::DeclinedGeneric);
        $ab = PaymentResult::cancelled();

        self::assertSame([PaymentStatus::Succeeded, 'REF-1', null], [$ok->status, $ok->reference, $ok->reason]);
        self::assertSame([PaymentStatus::Failed, null, PaymentFailureReason::DeclinedGeneric], [$ko->status, $ko->reference, $ko->reason]);
        self::assertSame([PaymentStatus::Cancelled, null, null], [$ab->status, $ab->reference, $ab->reason]);
    }

    public function testRefundSansAppelEtReferenceDedieeAuRemboursement(): void
    {
        $g = $this->passerelle();

        self::assertSame(PaymentProvider::Fake, $g->provider());
        $remboursement = $g->refund($this->commande());
        self::assertMatchesRegularExpression('/^FAKE-REFUND-[0-9A-F]{16}$/', $remboursement->reference);
        self::assertSame(RefundStatus::Succeeded, $remboursement->status, 'Remboursement factice : succès immédiat.');
        $g->abandon($this->commande());
    }

    public function testChaqueRemboursementRecoitUneReferenceDistincte(): void
    {
        $g = $this->passerelle();
        $references = [];
        for ($i = 0; $i < 100; ++$i) {
            $references[] = $g->refund($this->commande())->reference;
        }

        self::assertCount(100, array_unique($references), 'Deux remboursements factices ne doivent jamais partager une référence.');
        foreach ($references as $reference) {
            self::assertMatchesRegularExpression('/^FAKE-REFUND-[0-9A-F]{16}$/', $reference);
        }
    }

    public function testRefundEtAbandonNeToucheniALaCommandeNiAuReseau(): void
    {
        // Le routeur est un double sans comportement : un appel de `generate()` ferait échouer le test.
        $routeur = $this->createMock(UrlGeneratorInterface::class);
        $routeur->expects(self::never())->method('generate');
        $g = new FakePaymentGateway($routeur);
        $order = $this->commande();

        $g->refund($order);
        $g->abandon($order);

        self::assertNull($order->getPaymentReference(), 'Le remboursement factice ne doit pas modifier la commande (c\'est la transition qui le fait).');
    }

    public function testInitiateRenvoieLaPageDeLaBanqueFactice(): void
    {
        $routeur = $this->createMock(UrlGeneratorInterface::class);
        $routeur->expects(self::once())->method('generate')->with('app_fake_payment', self::anything())->willReturn('/fr/paiement/abc');

        $adresse = new PostalAddress('Anne', 'Dupont', '1 rue de la Paix', '75002', 'Paris', 'FR');
        $order = new Order(new User('anne@example.test', 'Anne', 'Dupont'), $adresse, $adresse, 'fr');

        self::assertSame('/fr/paiement/abc', (new FakePaymentGateway($routeur))->initiate($order));
    }
}

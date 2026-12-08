<?php

declare(strict_types=1);

namespace App\Tests\Service\Checkout;

use App\Service\Checkout\CheckoutSession;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CheckoutSessionTest extends TestCase
{
    private Session $session;
    private CheckoutSession $checkout;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $stack = new RequestStack();
        $stack->push($request);
        $this->checkout = new CheckoutSession($stack);
    }

    public function testRetrouveLaCommandeDeLaMemeEmpreinte(): void
    {
        $this->checkout->remember('abc', 'order-1');

        self::assertSame('order-1', $this->checkout->findOrderId('abc'));
    }

    public function testEmpreinteDifferenteNeRetrouveRien(): void
    {
        $this->checkout->remember('abc', 'order-1');

        self::assertNull($this->checkout->findOrderId('autre'), 'Une autre empreinte ne doit pas rediriger vers la commande.');
    }

    public function testEmpreinteVideNeRetrouveJamaisRien(): void
    {
        $this->checkout->remember('', 'order-1');

        self::assertNull($this->checkout->findOrderId(''), 'Un panier vide ne doit jamais être associé à une commande.');
    }

    public function testRienEnSessionRetourneNull(): void
    {
        self::assertNull($this->checkout->findOrderId('abc'));
    }

    public function testDonneesDeSessionCorrompuesRetournentNull(): void
    {
        $this->session->set(CheckoutSession::SESSION_KEY, 'corrompu');
        self::assertNull($this->checkout->findOrderId('abc'));

        $this->session->set(CheckoutSession::SESSION_KEY, ['fingerprint' => 'abc', 'order' => 42]);
        self::assertNull($this->checkout->findOrderId('abc'), 'Un identifiant de commande non textuel doit être ignoré.');
    }

    public function testLaDerniereCommandeEcraseLaPrecedente(): void
    {
        $this->checkout->remember('abc', 'order-1');
        $this->checkout->remember('def', 'order-2');

        self::assertNull($this->checkout->findOrderId('abc'));
        self::assertSame('order-2', $this->checkout->findOrderId('def'));
    }
}

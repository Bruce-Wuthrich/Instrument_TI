<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Order\OrderEmailContextFactory;
use App\Service\Payment\OrderConfirmationMailer;
use App\Service\PriceFormatter;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderConfirmationMailerTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testUnePanneSmtpEstJournaliseeSansLeverNiBloquerLesAutresEmails(): void
    {
        self::bootKernel();
        $a = OrderFactory::createOne();
        $b = OrderFactory::createOne();
        $appels = 0;
        $transport = $this->createStub(MailerInterface::class);
        $transport->method('send')->willReturnCallback(static function (RawMessage $m) use (&$appels): void {
            if (1 === ++$appels) {
                throw new TransportException('SMTP indisponible');
            }
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('Échec'), self::arrayHasKey('order'));
        $mailer = new OrderConfirmationMailer($transport, new OrderEmailContextFactory(new PriceFormatter()), $logger, self::getContainer()->get('translator'), 'boutique@test.local');
        $mailer->remember($a);
        $mailer->remember($b);

        $mailer->sendPending();

        self::assertSame(2, $appels, 'La panne sur le premier email ne doit pas empêcher le second.');
    }

    public function testLEmailContientLesLignesFigeesEtLeTotalEnEuros(): void
    {
        self::bootKernel();
        $p = ProductFactory::createOne(['name' => 'Violon de maître', 'priceInCents' => 123456, 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$p, 2]]]);
        $p->setName('Nom modifié après achat');
        $mailer = self::getContainer()->get(OrderConfirmationMailer::class);

        $mailer->remember($order);
        $mailer->sendPending();

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $message);
        $html = (string) $message->getHtmlBody();
        self::assertStringContainsString('Violon de maître', $html, 'L\'email doit reprendre le nom figé du snapshot.');
        self::assertStringNotContainsString('Nom modifié après achat', $html);
        self::assertStringContainsString(self::getContainer()->get(PriceFormatter::class)->format(246912), $html, 'Total attendu : 2 × 1 234,56 €.');
    }

    public function testSendPendingEstIdempotent(): void
    {
        self::bootKernel();
        $mailer = self::getContainer()->get(OrderConfirmationMailer::class);
        $mailer->remember(OrderFactory::createOne());

        $mailer->sendPending();
        $mailer->sendPending();

        self::assertEmailCount(1, message: 'Un second sendPending ne doit pas renvoyer l\'email.');
    }

    public function testLEmailEstRenduDansLaLangueDeLaCommande(): void
    {
        self::bootKernel();
        $p = ProductFactory::createOne(['name' => 'Violon', 'priceInCents' => 123456, 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$p, 1]], 'locale' => 'nl']);
        $mailer = self::getContainer()->get(OrderConfirmationMailer::class);

        $mailer->remember($order);
        $mailer->sendPending();

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Bridge\Twig\Mime\TemplatedEmail::class, $message);
        self::assertSame('nl', $message->getLocale());
        self::assertSame('Bevestiging van uw bestelling', $message->getSubject());
        self::assertStringContainsString(self::getContainer()->get(PriceFormatter::class)->format(123456, 'nl'), (string) $message->getHtmlBody());
        self::assertStringContainsString('<html lang="nl">', (string) $message->getHtmlBody(), 'L\'attribut lang doit suivre la langue de la commande.');
    }
}

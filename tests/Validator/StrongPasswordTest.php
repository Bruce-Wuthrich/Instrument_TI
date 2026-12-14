<?php

declare(strict_types=1);

namespace App\Tests\Validator;

use App\Dto\RegistrationData;
use App\Dto\ResetPasswordData;
use App\Validator\StrongPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Contrainte composée `StrongPassword` : source unique de l'inscription et de la réinitialisation (ADR 0008, §7). */
final class StrongPasswordTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function motsDePasse(): iterable
    {
        yield 'vide' => ['', 'Le mot de passe est obligatoire'];
        yield 'trop court' => ['Ab1!x', 'au moins 10 caractères'];
        yield 'faible' => ['1234567890', 'trop faible'];
        yield 'solide' => ['Violoncelle-Stradivari-1707!', null];
    }

    /**
     * @return list<string>
     */
    private function messages(object $objet): array
    {
        self::bootKernel();
        $messages = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($objet) as $violation) {
            if ('plainPassword' === $violation->getPropertyPath()) {
                $messages[] = (string) $violation->getMessage();
            }
        }

        return $messages;
    }

    #[DataProvider('motsDePasse')]
    public function testLesDeuxDtoDonnentLesMemesMessages(string $motDePasse, ?string $attendu): void
    {
        $reset = new ResetPasswordData();
        $reset->plainPassword = $motDePasse;
        $inscription = new RegistrationData();
        $inscription->email = 'a@test.fr';
        $inscription->firstName = 'A';
        $inscription->lastName = 'B';
        $inscription->plainPassword = $motDePasse;

        $messagesReset = $this->messages($reset);
        $messagesInscription = $this->messages($inscription);

        self::assertSame($messagesInscription, $messagesReset, 'L\'inscription et la réinitialisation doivent partager les mêmes règles et messages.');
        if (null === $attendu) {
            self::assertSame([], $messagesReset);
        } else {
            self::assertNotSame([], $messagesReset, 'Le mot de passe doit être refusé.');
            self::assertStringContainsString($attendu, $messagesReset[0]);
        }
    }

    public function testLesDeuxDtoUtilisentLaContrainteCompose(): void
    {
        foreach ([ResetPasswordData::class, RegistrationData::class] as $classe) {
            $attributs = (new \ReflectionProperty($classe, 'plainPassword'))->getAttributes(StrongPassword::class);
            self::assertCount(1, $attributs, $classe.' doit porter #[StrongPassword].');
        }
    }

    public function testUnMotDePasseDe4097CaracteresEstRefuse(): void
    {
        $dto = new ResetPasswordData();
        $dto->plainPassword = str_repeat('aB3!', 1025);

        self::assertNotSame([], $this->messages($dto), 'La longueur maximale (4096) borne le coût du hachage.');
    }
}

<?php

declare(strict_types=1);

namespace App\Log;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Masque le jeton de réinitialisation du mot de passe dans les journaux Monolog (ADR 0008, révision 3).
 *
 * Processeur de logger (tous les canaux) : il s'applique avant tout handler, donc avant le tampon de
 * `fingers_crossed`, qui publie en production les enregistrements tamponnés lors d'une erreur. Il masque :
 * - `route_parameters.token` quand la route est `app_reset_password` (ou l'une de ses variantes localisées) ;
 * - le segment du jeton dans toute chaîne (message, contexte, `extra`, messages d'exception) contenant l'un des
 *   quatre chemins localisés `/{langue}/{reinitialiser-mot-de-passe|reset-password|restablecer-contrasena|wachtwoord-herstellen}/{jeton}`.
 * Les enregistrements sans jeton sont renvoyés tels quels (même instance).
 */
#[AsMonologProcessor]
final class ResetPasswordTokenProcessor implements ProcessorInterface
{
    public const string MASK = '***';

    private const string ROUTE = 'app_reset_password';

    /** Même motif que les journaux nginx et Caddy : préfixe de langue, chemin localisé, puis le segment du jeton. */
    private const string PATTERN = '#(/[a-z]{2}/(?:reinitialiser-mot-de-passe|reset-password|restablecer-contrasena|wachtwoord-herstellen)/)[^/?\#\s"\'<>]+#';

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $this->maskRouteParameters($record->context);
        $context = $this->maskValue($context);
        $extra = $this->maskValue($record->extra);
        $message = self::maskString($record->message);

        if ($context === $record->context && $extra === $record->extra && $message === $record->message) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    public static function maskString(string $value): string
    {
        if (!str_contains($value, '/')) {
            return $value;
        }

        return preg_replace(self::PATTERN, '${1}'.self::MASK, $value) ?? $value;
    }

    /**
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private function maskRouteParameters(array $context): array
    {
        $route = $context['route'] ?? null;
        if (!\is_string($route) || (self::ROUTE !== $route && !str_starts_with($route, self::ROUTE.'.'))) {
            return $context;
        }

        if (\is_array($context['route_parameters'] ?? null) && \array_key_exists('token', $context['route_parameters']) && null !== $context['route_parameters']['token']) {
            $context['route_parameters']['token'] = self::MASK;
        }

        return $context;
    }

    private function maskValue(mixed $value): mixed
    {
        if (\is_string($value)) {
            return self::maskString($value);
        }

        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->maskValue($item);
            }

            return $value;
        }

        if ($value instanceof \Throwable && self::throwableContainsToken($value)) {
            return MaskedException::fromThrowable($value);
        }

        return $value;
    }

    private static function throwableContainsToken(\Throwable $e): bool
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            if (self::maskString($current->getMessage()) !== $current->getMessage()) {
                return true;
            }
        }

        return false;
    }
}

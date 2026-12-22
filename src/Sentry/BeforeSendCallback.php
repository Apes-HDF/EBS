<?php

declare(strict_types=1);

namespace App\Sentry;

use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Filtre les événements envoyés à Sentry : les erreurs "client" (HTTP 4xx, accès refusé,
 * authentification) ne sont pas des bugs applicatifs et ne doivent pas remonter.
 */
final class BeforeSendCallback
{
    /**
     * Environnements Sentry hors prod (voir helm/chart/values-nonprod.yaml). Liste fermée :
     * un environnement absent, vide ou inconnu n'est jamais filtré.
     */
    private const NON_PROD_ENVIRONMENTS = ['nonprod', 'staging', 'preprod'];

    /**
     * Messages des erreurs PDO de connexion perdue ou refusée (base arrêtée ou redémarrée).
     */
    private const DB_CONNECTION_MESSAGES = ['SQLSTATE[08006]', 'terminating connection due to administrator command'];

    public function __invoke(Event $event, ?EventHint $hint): ?Event
    {
        $exception = $hint?->exception;

        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
            return null;
        }

        if ($exception instanceof AccessDeniedException || $exception instanceof AuthenticationException) {
            return null;
        }

        // Les préprods sont coupées la nuit et le week-end : au redémarrage, les commandes lancées
        // avant la base remontent des erreurs de connexion qui ne sont que du bruit.
        if (null !== $exception && $this->isNonProd($event) && $this->isDbConnectionError($exception)) {
            return null;
        }

        return $event;
    }

    private function isNonProd(Event $event): bool
    {
        return \in_array($event->getEnvironment(), self::NON_PROD_ENVIRONMENTS, true);
    }

    /**
     * Parcourt la chaîne des exceptions : Messenger enveloppe l'erreur Doctrine
     * (TransportException, HandlerFailedException).
     */
    private function isDbConnectionError(\Throwable $exception): bool
    {
        for ($e = $exception; null !== $e; $e = $e->getPrevious()) {
            // ConnectionLost hérite de ConnectionException.
            if ($e instanceof ConnectionException) {
                return true;
            }

            if ($e instanceof \PDOException || $e instanceof PdoDriverException) {
                foreach (self::DB_CONNECTION_MESSAGES as $message) {
                    if (str_contains($e->getMessage(), $message)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * RG2 : une réservation active de l'objet chevauche la période demandée.
 * Sans dates (conflit détecté par la contrainte EXCLUDE), le message reste générique.
 */
final class PeriodeIndisponibleException extends ReservationRefuseeException
{
    public function __construct(?\DateTimeImmutable $debut = null, ?\DateTimeImmutable $fin = null, ?\Throwable $previous = null)
    {
        $periode = null !== $debut && null !== $fin
            ? \sprintf('du %s au %s', $debut->format('d/m/Y'), $fin->format('d/m/Y'))
            : 'sur une partie de cette période';

        parent::__construct(\sprintf('Cet objet est déjà réservé %s. Choisissez d\'autres dates.', $periode), 0, $previous);
    }
}

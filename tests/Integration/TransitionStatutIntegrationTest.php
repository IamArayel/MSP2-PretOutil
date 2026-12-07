<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Enum\EtatObjet;
use App\Enum\StatutReservation;
use App\Tests\Integration\Repository\DonneesDeTestTrait;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Déclencheur tg_reservation_transition_statut sur la vraie base de test, avec le compte
 * applicatif pretoutil_app : seules les transitions du cycle de vie sont acceptées
 * (Confirmée -> En cours ou Annulée ; En cours -> Terminée), quel que soit le code qui écrit.
 *
 * Chaque test s'exécute dans une transaction annulée à la fin : la base reste vide.
 */
final class TransitionStatutIntegrationTest extends KernelTestCase
{
    use DonneesDeTestTrait;

    private const string VIOLATION_CHECK = '23514';

    private Utilisateur $adherent;

    protected function setUp(): void
    {
        $this->ouvrirTransaction();
        $this->adherent = $this->utilisateur('Transition');
    }

    protected function tearDown(): void
    {
        $this->annulerTransaction();
        parent::tearDown();
    }

    /** Cycle complet écrit par l'application : sortie puis retour. */
    public function testCycleNominalAccepte(): void
    {
        $reservation = $this->nouvelleReservation(StatutReservation::Confirmee);

        $reservation->enregistrerSortie($this->adherent, $this->jour('2026-12-12 09:00'))->setStatut(StatutReservation::EnCours);
        $this->entityManager->flush();
        $reservation->enregistrerRetour($this->adherent, $this->jour('2026-12-14 18:00'), EtatObjet::Bon)->setStatut(StatutReservation::Terminee);
        $this->entityManager->flush();

        self::assertSame('terminee', $this->statutEnBase($reservation));
    }

    public function testAnnulationAcceptee(): void
    {
        $reservation = $this->nouvelleReservation(StatutReservation::Confirmee);

        $reservation->setStatut(StatutReservation::Annulee);
        $this->entityManager->flush();

        self::assertSame('annulee', $this->statutEnBase($reservation));
    }

    /** Le déclencheur ne s'exécute que si le statut change. */
    public function testMiseAJourSansChangementDeStatutAcceptee(): void
    {
        $reservation = $this->nouvelleReservation(StatutReservation::Terminee);

        self::assertSame(1, $this->connexion->executeStatement('UPDATE reservation SET statut = statut WHERE id = ?', [$reservation->getId()]));
    }

    /** @return iterable<string, array{StatutReservation, string}> */
    public static function transitionsInterdites(): iterable
    {
        yield 'annulée remise en confirmée' => [StatutReservation::Annulee, "UPDATE reservation SET statut = 'confirmee' WHERE id = ?"];
        yield 'terminée remise en cours' => [StatutReservation::Terminee, "UPDATE reservation SET statut = 'en_cours', retour_le = NULL, retour_par_id = NULL, etat_retour = NULL WHERE id = ?"];
        yield 'en cours annulée' => [StatutReservation::EnCours, "UPDATE reservation SET statut = 'annulee', sortie_le = NULL, sortie_par_id = NULL WHERE id = ?"];
        yield 'confirmée terminée sans sortie' => [StatutReservation::Confirmee, "UPDATE reservation SET statut = 'terminee' WHERE id = ?"];
    }

    /**
     * Les colonnes de sortie et de retour sont mises en cohérence avec le nouveau statut :
     * le refus vient du déclencheur et non de ck_reservation_cycle_de_vie (sauf le dernier cas,
     * où le déclencheur, exécuté avant les contraintes CHECK, refuse le premier).
     */
    #[DataProvider('transitionsInterdites')]
    public function testTransitionInterditeRefusee(StatutReservation $depart, string $sql): void
    {
        $reservation = $this->nouvelleReservation($depart);

        try {
            $this->connexion->executeStatement($sql, [$reservation->getId()]);
            self::fail('Le déclencheur tg_reservation_transition_statut aurait dû refuser la transition');
        } catch (DriverException $e) {
            self::assertSame(self::VIOLATION_CHECK, $e->getSQLState());
            self::assertStringContainsString('Transition de statut interdite', $e->getMessage());
        }
    }

    private function nouvelleReservation(StatutReservation $statut): Reservation
    {
        return $this->reservation($this->adherent, $this->objet($this->categorie('Transitions (test)'), 'Perceuse'), '2026-12-12', '2026-12-14', $statut);
    }

    private function statutEnBase(Reservation $reservation): string
    {
        return (string) $this->connexion->fetchOne('SELECT statut FROM reservation WHERE id = ?', [$reservation->getId()]);
    }
}

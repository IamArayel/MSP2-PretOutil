<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Categorie;
use App\Entity\Objet;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Enum\StatutReservation;
use App\Repository\ReservationRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Requêtes des réservations sur PostgreSQL : disponibilité (E4, RG2), réservations de
 * l'adhérent (E5), sorties et retours (E6, US7, US8, RG7), suppression d'un objet (E7, US6).
 * Les règles du service qui les utilise sont testées dans ReservationServiceIntegrationTest.
 */
final class ReservationRepositoryIntegrationTest extends KernelTestCase
{
    use DonneesDeTestTrait;

    private ReservationRepository $repository;
    private Categorie $categorie;
    private Utilisateur $adherent;

    protected function setUp(): void
    {
        $this->ouvrirTransaction();
        $this->repository = self::getContainer()->get(ReservationRepository::class);
        $this->categorie = $this->categorie('Outillage (test)');
        $this->adherent = $this->utilisateur('Adherent');
    }

    protected function tearDown(): void
    {
        $this->annulerTransaction();
        parent::tearDown();
    }

    /** RG2 : bornes incluses ; une réservation annulée ou terminée ne bloque pas. */
    public function testExisteChevauchement(): void
    {
        $objet = $this->objet($this->categorie, 'Perceuse');
        $this->reservation($this->adherent, $objet, '2026-12-12', '2026-12-14');
        $this->reservation($this->adherent, $objet, '2026-12-20', '2026-12-22', StatutReservation::Annulee);
        $this->reservation($this->adherent, $objet, '2026-12-01', '2026-12-03', StatutReservation::Terminee);

        self::assertTrue($this->chevauche($objet, '2026-12-14', '2026-12-16'), 'Même jour de fin et de début');
        self::assertTrue($this->chevauche($objet, '2026-12-10', '2026-12-20'), 'Période qui englobe');
        self::assertFalse($this->chevauche($objet, '2026-12-15', '2026-12-16'));
        self::assertFalse($this->chevauche($objet, '2026-12-20', '2026-12-22'), 'Réservation annulée');
        self::assertFalse($this->chevauche($objet, '2026-12-01', '2026-12-03'), 'Réservation terminée');
    }

    /** E4 : seules les périodes actives encore à venir, de la plus proche à la plus lointaine. */
    public function testPeriodesReservees(): void
    {
        $objet = $this->objet($this->categorie, 'Perceuse');
        $this->reservation($this->adherent, $objet, '2026-12-20', '2026-12-22');
        $this->reservation($this->adherent, $objet, '2026-12-08', '2026-12-11', StatutReservation::EnCours);
        $this->reservation($this->adherent, $objet, '2026-12-01', '2026-12-05', StatutReservation::Terminee);
        $this->reservation($this->adherent, $objet, '2026-12-15', '2026-12-16', StatutReservation::Annulee);

        $periodes = array_map(
            static fn (array $p): string => $p['dateDebut']->format('d').'-'.$p['dateFin']->format('d'),
            $this->repository->periodesReservees($objet, $this->jour('2026-12-10')),
        );

        self::assertSame(['08-11', '20-22'], $periodes);
    }

    public function testExisteRetourEnRetardEtObjetEstSorti(): void
    {
        $enRetard = $this->objet($this->categorie, 'En retard');
        $this->reservation($this->adherent, $enRetard, '2026-12-01', '2026-12-05', StatutReservation::EnCours);
        $aLHeure = $this->objet($this->categorie, 'À l\'heure');
        $this->reservation($this->adherent, $aLHeure, '2026-12-08', '2026-12-10', StatutReservation::EnCours);
        $rentre = $this->objet($this->categorie, 'Rentré');
        $this->reservation($this->adherent, $rentre, '2026-12-01', '2026-12-05', StatutReservation::Terminee);

        $aujourdhui = $this->jour('2026-12-10');
        self::assertTrue($this->repository->existeRetourEnRetard($enRetard, $aujourdhui));
        self::assertFalse($this->repository->existeRetourEnRetard($aLHeure, $aujourdhui), 'Le jour de fin n\'est pas un retard');
        self::assertFalse($this->repository->existeRetourEnRetard($rentre, $aujourdhui));

        self::assertTrue($this->repository->objetEstSorti($aLHeure));
        self::assertFalse($this->repository->objetEstSorti($rentre));
    }

    /** RG4 : seules les réservations confirmées ou en cours de l'adhérent comptent. */
    public function testCompterActives(): void
    {
        $autre = $this->utilisateur('Autre');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'A'), '2026-12-12', '2026-12-14');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'B'), '2026-12-08', '2026-12-12', StatutReservation::EnCours);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'C'), '2026-12-12', '2026-12-14', StatutReservation::Annulee);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'D'), '2026-12-01', '2026-12-03', StatutReservation::Terminee);
        $this->reservation($autre, $this->objet($this->categorie, 'E'), '2026-12-12', '2026-12-14');

        self::assertSame(2, $this->repository->compterActives($this->adherent));
    }

    /** E5 : à venir, puis en cours, puis terminées et annulées ; par date de début décroissante. */
    public function testListerPourAdherent(): void
    {
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Terminée'), '2026-12-01', '2026-12-03', StatutReservation::Terminee);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Confirmée proche'), '2026-12-12', '2026-12-14');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'En cours'), '2026-12-08', '2026-12-12', StatutReservation::EnCours);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Annulée'), '2026-12-05', '2026-12-06', StatutReservation::Annulee);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Confirmée lointaine'), '2026-12-20', '2026-12-22');
        $this->reservation($this->utilisateur('Autre'), $this->objet($this->categorie, 'D\'un autre adhérent'), '2026-12-12', '2026-12-14');

        self::assertSame(
            ['Confirmée lointaine', 'Confirmée proche', 'En cours', 'Annulée', 'Terminée'],
            $this->nomsDesObjets($this->repository->listerPourAdherent($this->adherent)),
        );
    }

    /** E6 : confirmées dont la période a commencé, de la plus ancienne à la plus récente. */
    public function testSortiesAValider(): void
    {
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Aujourd\'hui'), '2026-12-10', '2026-12-12');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Avant-hier'), '2026-12-08', '2026-12-12');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Demain'), '2026-12-11', '2026-12-12');
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Déjà sorti'), '2026-12-08', '2026-12-12', StatutReservation::EnCours);

        self::assertSame(
            ['Avant-hier', 'Aujourd\'hui'],
            $this->nomsDesObjets($this->repository->sortiesAValider($this->jour('2026-12-10'))),
        );
    }

    /** E6 : objets sortis, retours en retard en premier. */
    public function testRetoursAttendus(): void
    {
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Fin le 12'), '2026-12-08', '2026-12-12', StatutReservation::EnCours);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Fin le 05'), '2026-12-01', '2026-12-05', StatutReservation::EnCours);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Rentré'), '2026-12-01', '2026-12-03', StatutReservation::Terminee);
        $this->reservation($this->adherent, $this->objet($this->categorie, 'Pas sorti'), '2026-12-12', '2026-12-14');

        self::assertSame(['Fin le 05', 'Fin le 12'], $this->nomsDesObjets($this->repository->retoursAttendus()));
    }

    /** RG7 : réservations à signaler quand l'objet revient hors service. */
    public function testConfirmeesPourObjet(): void
    {
        $objet = $this->objet($this->categorie, 'Perceuse');
        $this->reservation($this->adherent, $objet, '2026-12-20', '2026-12-22');
        $this->reservation($this->adherent, $objet, '2026-12-12', '2026-12-14');
        $this->reservation($this->adherent, $objet, '2026-12-08', '2026-12-10', StatutReservation::EnCours);
        $this->reservation($this->adherent, $objet, '2026-12-15', '2026-12-16', StatutReservation::Annulee);

        $debuts = array_map(
            static fn (Reservation $r): string => $r->getDateDebut()->format('Y-m-d'),
            $this->repository->confirmeesPourObjet($objet),
        );

        self::assertSame(['2026-12-12', '2026-12-20'], $debuts);
    }

    /** E3 et E7 : statut du jour de chaque objet affiché, en une seule requête. */
    public function testStatutsActifsAuJour(): void
    {
        $confirme = $this->objet($this->categorie, 'Confirmé aujourd\'hui');
        $this->reservation($this->adherent, $confirme, '2026-12-10', '2026-12-12');
        $enRetard = $this->objet($this->categorie, 'Sorti, en retard');
        $this->reservation($this->adherent, $enRetard, '2026-12-01', '2026-12-05', StatutReservation::EnCours);
        $plusTard = $this->objet($this->categorie, 'Réservé plus tard');
        $this->reservation($this->adherent, $plusTard, '2026-12-20', '2026-12-22');

        $statuts = $this->repository->statutsActifsAuJour([$confirme, $enRetard, $plusTard], $this->jour('2026-12-10'));
        ksort($statuts); // sans ORDER BY, PostgreSQL rend les lignes dans un ordre quelconque

        self::assertSame([
            $confirme->getId() => [StatutReservation::Confirmee],
            $enRetard->getId() => [StatutReservation::EnCours],
        ], $statuts);
        self::assertSame([], $this->repository->statutsActifsAuJour([], $this->jour('2026-12-10')));
    }

    /** US6 : un objet déjà réservé, même par une réservation annulée, ne se supprime pas. */
    public function testObjetsDejaReservesEtExistePourObjet(): void
    {
        $annule = $this->objet($this->categorie, 'Réservation annulée');
        $this->reservation($this->adherent, $annule, '2026-12-12', '2026-12-14', StatutReservation::Annulee);
        $jamais = $this->objet($this->categorie, 'Jamais réservé');

        self::assertSame([$annule->getId() => true], $this->repository->objetsDejaReserves([$annule, $jamais]));
        self::assertSame([], $this->repository->objetsDejaReserves([]));
        self::assertTrue($this->repository->existePourObjet($annule));
        self::assertFalse($this->repository->existePourObjet($jamais));
    }

    /**
     * US7, US8 : verrouiller() relit la ligne en base. Un second gestionnaire voit donc le
     * statut déjà modifié par le premier, même si son entité en mémoire est périmée.
     */
    public function testVerrouillerRelitLeStatutEnBase(): void
    {
        $reservation = $this->reservation($this->adherent, $this->objet($this->categorie, 'Perceuse'), '2026-12-12', '2026-12-14');
        $this->connexion->executeStatement('UPDATE reservation SET statut = ? WHERE id = ?', [StatutReservation::Annulee->value, $reservation->getId()]);

        $this->repository->verrouiller($reservation);

        self::assertSame(StatutReservation::Annulee, $reservation->getStatut());
    }

    private function chevauche(Objet $objet, string $debut, string $fin): bool
    {
        return null !== $this->repository->trouverChevauchement($objet, $this->jour($debut), $this->jour($fin));
    }

    /**
     * @param list<Reservation> $reservations
     *
     * @return list<string>
     */
    private function nomsDesObjets(array $reservations): array
    {
        return array_map(static fn (Reservation $r): string => $r->getObjet()->getNom(), $reservations);
    }
}

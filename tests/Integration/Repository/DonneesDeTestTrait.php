<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Categorie;
use App\Entity\Objet;
use App\Entity\Reservation;
use App\Entity\Utilisateur;
use App\Enum\EtatObjet;
use App\Enum\StatutReservation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Données créées par les tests d'intégration des repositories, sur la vraie base de test
 * (pretoutil_test) avec le compte applicatif pretoutil_app.
 *
 * Chaque test s'exécute dans une transaction annulée à la fin : la base reste vide.
 * Prérequis : base créée et migrée (README, section Tests).
 */
trait DonneesDeTestTrait
{
    private EntityManagerInterface $entityManager;
    private Connection $connexion;

    private function ouvrirTransaction(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connexion = $this->entityManager->getConnection();
        $this->connexion->beginTransaction();
    }

    private function annulerTransaction(): void
    {
        while ($this->connexion->isTransactionActive()) {
            $this->connexion->rollBack();
        }
    }

    private function categorie(string $libelle): Categorie
    {
        $categorie = (new Categorie())->setLibelle($libelle);
        $this->entityManager->persist($categorie);
        $this->entityManager->flush();

        return $categorie;
    }

    private function objet(Categorie $categorie, string $nom, EtatObjet $etat = EtatObjet::Bon, bool $actif = true): Objet
    {
        $objet = (new Objet())
            ->setCategorie($categorie)
            ->setNom($nom)
            ->setDescription('Créé par un test d\'intégration.')
            ->setEtat($etat)
            ->setActif($actif);
        $this->entityManager->persist($objet);
        $this->entityManager->flush();

        return $objet;
    }

    private function utilisateur(string $nom, string $prenom = 'Test', bool $actif = true): Utilisateur
    {
        $utilisateur = (new Utilisateur())
            ->setEmail(strtolower($prenom.'.'.$nom).'@integration.test')
            ->setNom($nom)
            ->setPrenom($prenom)
            ->setMotDePasse('empreinte-non-utilisee')
            ->setActif($actif);
        $this->entityManager->persist($utilisateur);
        $this->entityManager->flush();

        return $utilisateur;
    }

    /**
     * Réservation au statut voulu. Les champs de sortie et de retour sont remplis comme
     * l'exige ck_reservation_cycle_de_vie (en cours : sortie ; terminée : sortie et retour).
     */
    private function reservation(Utilisateur $adherent, Objet $objet, string $debut, string $fin, StatutReservation $statut = StatutReservation::Confirmee): Reservation
    {
        $reservation = new Reservation($adherent, $objet, $this->jour($debut), $this->jour($fin));

        if (StatutReservation::EnCours === $statut || StatutReservation::Terminee === $statut) {
            $reservation->enregistrerSortie($adherent, $this->jour($debut));
        }
        if (StatutReservation::Terminee === $statut) {
            $reservation->enregistrerRetour($adherent, $this->jour($fin), EtatObjet::Bon);
        }
        $reservation->setStatut($statut);

        $this->entityManager->persist($reservation);
        $this->entityManager->flush();

        return $reservation;
    }

    private function jour(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }
}

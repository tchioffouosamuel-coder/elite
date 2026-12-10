<?php

namespace App\Services;

/**
 * Catalogue des préférences configurables par établissement — porte les
 * réglages retrouvés dans _smapp (table `settings`, écran `preferences.php`)
 * dont plusieurs n'étaient en réalité jamais lus par le reste du code
 * (ex : encouragement/felicitations, avertissement/blame conduite). Ici
 * chaque clé est effectivement branchée : cf. MoyenneService::mentionTravail()
 * et ::mentionConduite().
 */
class SettingsCatalog
{
    /**
     * @return array<int, array{key:string, groupe:string, type:string, options?:array, default: string|int|float, label_fr:string, label_en:string}>
     */
    public static function definitions(): array
    {
        return [
            [
                'key' => 'num_sequences',
                'groupe' => 'evaluations',
                'type' => 'select',
                'options' => [2, 3],
                'default' => 2,
                'label_fr' => 'Nombre de séquences par trimestre',
                'label_en' => 'Sequences per term',
            ],
            /*
             * Une séquence entièrement notée se verrouille : l'enseignant ne
             * peut plus la reprendre sans une dérogation ponctuelle de la
             * direction ({@see \App\Services\NoteService::peutModifierSequence()}).
             * C'est le garde-fou contre la réécriture d'une note déjà
             * communiquée — mais une école dont les ajustements arrivent au
             * long du trimestre y voit une entrave, puisque la validation du
             * trimestre ferme déjà la saisie pour de bon. Réglage par école :
             * elle choisit lequel des deux verrous la protège.
             */
            [
                'key' => 'verrou_sequence_complete',
                'groupe' => 'evaluations',
                'type' => 'select',
                'options' => ['oui', 'non'],
                'default' => 'oui',
                'label_fr' => 'Verrouiller une séquence dès qu\'elle est complète',
                'label_en' => 'Lock a sequence once it is complete',
            ],
            [
                'key' => 'empty_cancel',
                'groupe' => 'evaluations',
                'type' => 'select',
                'options' => ['cancel', 'zero'],
                'default' => 'cancel',
                'label_fr' => 'Note de séquence non saisie',
                'label_en' => 'Missing sequence grade',
            ],
            [
                'key' => 'min_coef_per',
                'groupe' => 'evaluations',
                'type' => 'number',
                'default' => 50,
                'label_fr' => 'Seuil de remplissage des notes considéré "à jour" (%)',
                'label_en' => 'Grade-filling threshold considered "up to date" (%)',
            ],
            [
                'key' => 'honour_roll',
                'groupe' => 'palmares',
                'type' => 'number',
                'default' => 14,
                'label_fr' => 'Palmarès — moyenne minimale',
                'label_en' => 'Honor roll — minimum average',
            ],
            [
                'key' => 'honour_attendance_max',
                'groupe' => 'palmares',
                'type' => 'number',
                'default' => 20,
                'label_fr' => 'Palmarès — heures non justifiées maximum',
                'label_en' => 'Honor roll — max unexcused hours',
            ],
            [
                'key' => 'felicitations_min',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 16,
                'label_fr' => 'Mention "Félicitations" — moyenne minimale',
                'label_en' => '"With honors" mention — minimum average',
            ],
            [
                'key' => 'encouragements_min',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 14,
                'label_fr' => 'Mention "Encouragements" — moyenne minimale',
                'label_en' => '"Encouraged" mention — minimum average',
            ],
            [
                'key' => 'avertissement_travail_min',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 8,
                'label_fr' => 'Avertissement travail — moyenne minimale',
                'label_en' => 'Academic warning — minimum average',
            ],
            [
                'key' => 'avertissement_travail_max',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 10,
                'label_fr' => 'Avertissement travail — moyenne maximale',
                'label_en' => 'Academic warning — maximum average',
            ],
            [
                'key' => 'blame_travail_max',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 8,
                'label_fr' => 'Blâme travail — en dessous de cette moyenne',
                'label_en' => 'Academic reprimand — below this average',
            ],
            [
                'key' => 'avertissement_conduite_min',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 10,
                'label_fr' => 'Avertissement conduite — heures non justifiées minimales',
                'label_en' => 'Conduct warning — minimum unexcused hours',
            ],
            [
                'key' => 'avertissement_conduite_max',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 20,
                'label_fr' => 'Avertissement conduite — heures non justifiées maximales',
                'label_en' => 'Conduct warning — maximum unexcused hours',
            ],
            [
                'key' => 'blame_conduite_min',
                'groupe' => 'mentions',
                'type' => 'number',
                'default' => 20,
                'label_fr' => 'Blâme conduite — à partir de ce nombre d\'heures',
                'label_en' => 'Conduct reprimand — from this many hours',
            ],
            [
                // _smapp imprimait « CR 1357 » en dur sur chaque photo d'examen :
                // le code du centre est propre à l'établissement, il se règle ici.
                'key' => 'centre_examen',
                'groupe' => 'examens',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Code du centre d\'examen (imprimé sur les photos DECC/OBC)',
                'label_en' => 'Examination centre code (printed on DECC/OBC photos)',
            ],
            // Primaire et maternelle : le passage en classe supérieure se décide
            // sur la moyenne annuelle (archange, decision.php — seuil par défaut 10).
            [
                'key' => 'passage_moyenne_min',
                'groupe' => 'passage',
                'type' => 'number',
                'default' => 10,
                'label_fr' => 'Passage en classe supérieure — moyenne annuelle minimale',
                'label_en' => 'Promotion to next class — minimum annual average',
            ],
            // Mentions signataires et légales des documents officiels. Le
            // certificat de scolarité les imprime ; elles diffèrent d'une école
            // du complexe à l'autre (arrêté de création, comptes, immatriculation)
            // et ne peuvent donc pas être écrites en dur dans le générateur.
            [
                'key' => 'chef_etablissement',
                'groupe' => 'documents',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Nom du chef d'établissement (signataire des documents)",
                'label_en' => 'Head of school (signs official documents)',
            ],
            [
                'key' => 'chef_etablissement_titre',
                'groupe' => 'documents',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Titre du signataire (défaut : La Directrice en maternelle et au primaire, Le Chef d'Établissement au secondaire)",
                'label_en' => 'Signatory title (defaults to The Head Teacher in nursery and primary, The Principal in secondary)',
            ],
            /*
             * Bande sous les trois colonnes de l'en-tête. Elle était composée
             * d'office à partir de l'arrêté d'ouverture puis de l'adresse, du
             * téléphone et de l'e-mail de la fiche établissement — un ordre et
             * une ponctuation que l'école ne pouvait pas changer, alors que
             * c'est son papier à en-tête. Renseignée, cette ligne remplace
             * l'assemblage ; laissée vide, rien ne change.
             */
            [
                'key' => 'entete_bandeau',
                'groupe' => 'documents',
                'type' => 'richtext',
                'default' => '',
                'label_fr' => "Bande sous l'en-tête des documents (téléphone, adresse, arrêté…)",
                'label_en' => 'Band under the document header (phone, address, order…)',
            ],
            [
                'key' => 'mentions_legales',
                'groupe' => 'documents',
                'type' => 'richtext',
                'default' => '',
                'label_fr' => 'Mentions légales en pied de document (arrêté, comptes, immatriculation)',
                'label_en' => 'Legal notices in document footer (order, accounts, registration)',
            ],
            // Reçu de caisse (ticket thermique 80 mm) : deux réglages propres
            // à ce document, distincts des informations générales de l'école
            // (`schools.name`/`code`/`phone`), que d'autres documents utilisent
            // tels quels. Demandés par Elites-tech (points 4 et 5) : le sigle
            // affiché au centre de l'en-tête du reçu, et le téléphone imprimé
            // dessous, doivent pouvoir différer de ce qu'affichent les autres
            // documents sans toucher à la fiche établissement elle-même.
            [
                'key' => 'recu_nom_etablissement',
                'groupe' => 'documents',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Nom court affiché sur le reçu de caisse (défaut : code puis nom de l'établissement)",
                'label_en' => 'Short name printed on the cash receipt (defaults to the school code, then its name)',
            ],
            [
                'key' => 'recu_signataire',
                'groupe' => 'documents',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Signataire du reçu de caisse, sous lequel sont laissés la signature et le cachet (défaut : La Directrice / The Principal)',
                'label_en' => 'Cash receipt signatory, printed above the space left for the signature and stamp (defaults to La Directrice / The Principal)',
            ],
            [
                'key' => 'recu_telephone',
                'groupe' => 'documents',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Téléphone affiché sur le reçu de caisse (défaut : téléphone de l'établissement)",
                'label_en' => "Phone number printed on the cash receipt (defaults to the school's phone)",
            ],
            // Un élève dont le retard dépasse ce pourcentage de sa scolarité
            // apparaît sur la liste des insolvables — indépendant du statut
            // binaire impayé/partiel déjà utilisé à la caisse.
            [
                'key' => 'seuil_insolvabilite',
                'groupe' => 'finance',
                'type' => 'number',
                'default' => 0,
                'label_fr' => "Seuil d'insolvabilité — pourcentage de la scolarité restant dû (%)",
                'label_en' => 'Insolvency threshold — percentage of tuition still due (%)',
            ],
            // Au-delà de ce montant restant dû, l'espace parent masque les
            // notes de séquence de l'enfant (pas le bulletin officiel) et
            // invite à régulariser à la caisse. 0 désactive le blocage —
            // c'est le réglage par défaut, pour ne pas bloquer une école qui
            // n'a pas choisi cette politique.
            [
                'key' => 'seuil_blocage_notes',
                'groupe' => 'finance',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'Blocage des notes aux parents — montant restant dû au-delà duquel les notes de séquence sont masquées (FCFA, 0 = désactivé)',
                'label_en' => 'Grade lock for parents — amount still owed beyond which sequence grades are hidden (FCFA, 0 = disabled)',
            ],
            // Politiques d'établissement, affichées aux parents sur la carte
            // finance de leur enfant — pas de date par élève ou par classe, une
            // seule échéance pour toute l'école.
            // Tolérance après une échéance avant de compter le retard : une
            // famille qui règle le lendemain de la date ne doit pas basculer
            // sur la liste des insolvables entre-temps.
            [
                'key' => 'delai_grace_echeance',
                'groupe' => 'finance',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'Délai de grâce après une échéance avant de compter le retard (jours)',
                'label_en' => 'Grace period after a due date before counting arrears (days)',
            ],
            [
                'key' => 'date_limite_paiement',
                'groupe' => 'finance',
                'type' => 'date',
                'default' => '',
                'label_fr' => 'Date limite de paiement de la scolarité',
                'label_en' => 'Tuition payment deadline',
            ],
            [
                'key' => 'date_exclusion_insolvables',
                'groupe' => 'finance',
                'type' => 'date',
                'default' => '',
                'label_fr' => 'Date d\'exclusion des élèves insolvables',
                'label_en' => 'Exclusion date for insolvent students',
            ],
            /*
             * Cadre décoratif des bulletins de maternelle — la direction
             * voulait retrouver les bulletins illustrés confectionnés à la
             * main. Les thèmes sont dessinés par le logiciel
             * ({@see \App\Support\Pdf\DecorMaternelle}) et volontairement
             * géométriques : un décor livré ne peut pas reprendre de
             * personnages sous licence. Une école qui dispose de ses propres
             * illustrations devra passer par un décor téléversé — pas encore
             * proposé ici, pour ne pas offrir un choix sans image à lui
             * donner.
             *
             * Sans effet hors maternelle : les bulletins du primaire et du
             * secondaire ne portent pas de décor.
             */
            [
                'key' => 'decor_bulletin_maternelle',
                'groupe' => 'documents',
                'type' => 'select',
                'options' => ['etoiles', 'ballons', 'crayons', 'aucun'],
                // Décoré par défaut : la direction a tranché « n'importe
                // lequel convient », autant que la maternelle sorte des
                // bulletins illustrés sans qu'on ait à y penser. « aucun »
                // reste là pour y renoncer.
                'default' => 'etoiles',
                'label_fr' => 'Décor des bulletins de maternelle',
                'label_en' => 'Nursery report card decoration',
            ],
            /*
             * Demande de la direction : les familles téléversaient des
             * portraits de fantaisie, alors que l'école photographie
             * elle-même les élèves. Bloqué par défaut — l'établissement
             * rouvre la voie s'il préfère s'épargner la séance photo.
             *
             * Ne concerne que l'espace parents : le personnel muni de
             * `eleves.photo` reste seul maître de la photo d'un élève
             * (cf. `EleveController::photo()`).
             */
            [
                'key' => 'photo_eleve_par_parent',
                'groupe' => 'parents',
                'type' => 'select',
                'options' => ['non', 'oui'],
                'default' => 'non',
                'label_fr' => 'Autoriser les parents à ajouter la photo de leur enfant',
                'label_en' => 'Allow parents to upload their child\'s photo',
            ],
            // Configurables ici plutôt que dans `.env` : un mot de passe par
            // défaut qui ne dépend plus d'une variable serveur inaccessible
            // sans le devops, et modifiable par le super admin lui-même dès
            // qu'il en a besoin — voir CompteAgentService/CompteParentService.
            [
                'key' => 'mot_de_passe_defaut',
                'groupe' => 'personnel',
                'type' => 'text',
                'default' => 'Elite@2026',
                'label_fr' => 'Mot de passe par défaut des nouveaux comptes (personnel et parents)',
                'label_en' => 'Default password for new accounts (staff and parents)',
            ],
            [
                'key' => 'domaine_email',
                'groupe' => 'personnel',
                'type' => 'text',
                'default' => 'elite.school',
                'label_fr' => 'Domaine des adresses e-mail générées pour le personnel',
                'label_en' => 'Domain for generated staff email addresses',
            ],
            // Section I du rapport de rentrée MINEDUB — identité administrative
            // de l'établissement (arrondissement, textes d'ouverture, fondateur…),
            // absente du schéma `schools` qui ne porte que ce dont le reste de
            // l'application se sert (nom, contact, en-têtes).
            [
                'key' => 'arrondissement',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Arrondissement',
                'label_en' => 'District',
            ],
            [
                'key' => 'secteur',
                'groupe' => 'identite_etablissement',
                'type' => 'select',
                'options' => ['Privé', 'Public'],
                'default' => 'Privé',
                'label_fr' => 'Secteur',
                'label_en' => 'Sector',
            ],
            [
                'key' => 'cycle',
                'groupe' => 'identite_etablissement',
                'type' => 'select',
                'options' => ['Complet', 'Incomplet'],
                'default' => 'Complet',
                'label_fr' => 'Cycle',
                'label_en' => 'Cycle',
            ],
            [
                'key' => 'mode_fonctionnement',
                'groupe' => 'identite_etablissement',
                'type' => 'select',
                'options' => ['Plein temps', 'Mi-temps'],
                'default' => 'Plein temps',
                'label_fr' => 'Mode de fonctionnement',
                'label_en' => 'Operating mode',
            ],
            [
                'key' => 'annee_creation',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Année de création',
                'label_en' => 'Year founded',
            ],
            [
                'key' => 'annee_ouverture',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Année d'ouverture",
                'label_en' => 'Year opened',
            ],
            [
                'key' => 'numero_arrete_ouverture',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Arrêté/décision d'ouverture (n° et date)",
                'label_en' => 'Opening decree (no. and date)',
            ],
            [
                'key' => 'numero_autorisation_ouverture',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => "Autorisation d'ouverture (n° et date)",
                'label_en' => 'Opening authorization (no. and date)',
            ],
            [
                'key' => 'fondateur_nom',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Nom et prénom du fondateur',
                'label_en' => "Founder's name",
            ],
            [
                'key' => 'fondateur_contact',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Contact du fondateur',
                'label_en' => "Founder's contact",
            ],
            [
                'key' => 'directeur_nom',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Nom et prénom du directeur',
                'label_en' => "Director's name",
            ],
            [
                'key' => 'directeur_contact',
                'groupe' => 'identite_etablissement',
                'type' => 'text',
                'default' => '',
                'label_fr' => 'Contact du directeur',
                'label_en' => "Director's contact",
            ],

            /*
             * Taux de paie — barème « maison », celui effectivement appliqué
             * en pratique (cf. App\Services\Paie\BaremeMaison). Réglables ici
             * plutôt que par variable d'environnement : un taux qui change ne
             * doit pas exiger un redéploiement, et l'établissement qui répond
             * de ces chiffres devant la CNPS et le fisc doit pouvoir les
             * corriger lui-même. Les valeurs par défaut reprennent
             * config/paie.php telles quelles — rien ne change tant qu'un
             * super admin ne les modifie pas ici.
             */
            [
                'key' => 'paie_maison_tdl',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 0.38,
                'label_fr' => 'Taxe de développement local (%)',
                'label_en' => 'Local development tax (%)',
            ],
            [
                'key' => 'paie_maison_cfc_salarie',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 1.0,
                'label_fr' => 'Crédit Foncier — part salariale (%)',
                'label_en' => 'Housing fund — employee share (%)',
            ],
            [
                'key' => 'paie_maison_cfc_employeur',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 1.5,
                'label_fr' => 'Crédit Foncier — part patronale (%)',
                'label_en' => 'Housing fund — employer share (%)',
            ],
            [
                'key' => 'paie_maison_fne',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 1.0,
                'label_fr' => "Fonds National de l'Emploi — part patronale (%)",
                'label_en' => 'National employment fund — employer share (%)',
            ],
            [
                'key' => 'paie_maison_cnps_pension_salarie',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 4.2,
                'label_fr' => 'CNPS pension vieillesse — part salariale (%)',
                'label_en' => 'CNPS old-age pension — employee share (%)',
            ],
            [
                'key' => 'paie_maison_cnps_pension_employeur',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 4.2,
                'label_fr' => 'CNPS pension vieillesse — part patronale (%)',
                'label_en' => 'CNPS old-age pension — employer share (%)',
            ],
            [
                'key' => 'paie_maison_cnps_prestations_familiales',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 7.0,
                'label_fr' => 'CNPS prestations familiales — part patronale (%)',
                'label_en' => 'CNPS family benefits — employer share (%)',
            ],
            [
                'key' => 'paie_maison_cnps_accidents_travail',
                'groupe' => 'paie_permanents',
                'type' => 'number',
                'default' => 1.75,
                'label_fr' => 'CNPS accidents du travail — part patronale (%)',
                'label_en' => 'CNPS work injury — employer share (%)',
            ],

            /*
             * Taux de paie des vacataires — nouveau régime : à la différence
             * du salarié mensuel, un vacataire ne relève de la CNPS que si le
             * contrat le déclare (cf. Remuneration::cnps_actif), mais l'impôt
             * ci-dessous s'applique dès que la CNPS est réglée. Aucun taux
             * n'existait avant : les valeurs par défaut sont à 0, donc sans
             * effet tant qu'un super admin ne les a pas renseignées.
             */
            [
                'key' => 'paie_vacataire_cnps_pension_salarie',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'CNPS pension vieillesse — part salariale (%)',
                'label_en' => 'CNPS old-age pension — employee share (%)',
            ],
            [
                'key' => 'paie_vacataire_cnps_pension_employeur',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'CNPS pension vieillesse — part patronale (%)',
                'label_en' => 'CNPS old-age pension — employer share (%)',
            ],
            [
                'key' => 'paie_vacataire_cnps_prestations_familiales',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'CNPS prestations familiales — part patronale (%)',
                'label_en' => 'CNPS family benefits — employer share (%)',
            ],
            [
                'key' => 'paie_vacataire_cnps_accidents_travail',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'CNPS accidents du travail — part patronale (%)',
                'label_en' => 'CNPS work injury — employer share (%)',
            ],
            [
                'key' => 'paie_vacataire_impot_salarie',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'Impôt obligatoire — part salariale (%)',
                'label_en' => 'Mandatory tax — employee share (%)',
            ],
            [
                'key' => 'paie_vacataire_impot_employeur',
                'groupe' => 'paie_vacataires',
                'type' => 'number',
                'default' => 0,
                'label_fr' => 'Impôt obligatoire — part patronale (%)',
                'label_en' => 'Mandatory tax — employer share (%)',
            ],
        ];
    }

    public static function default(string $key): string|int|float|null
    {
        foreach (self::definitions() as $definition) {
            if ($definition['key'] === $key) {
                return $definition['default'];
            }
        }

        return null;
    }
}

import { createHashRouter } from 'react-router-dom'
import { AppLayout } from '@/app/AppLayout'
import { ProtectedRoute } from '@/app/ProtectedRoute'
import { DesktopClonageGate } from '@/features/desktop/DesktopClonageGate'
import { IdleLockGate } from '@/features/auth/IdleLockGate'
import { LoginPage } from '@/features/auth/pages/LoginPage'
import { ChangerMotDePassePage } from '@/features/auth/pages/ChangerMotDePassePage'
import { MotDePasseOubliePage } from '@/features/auth/pages/MotDePasseOubliePage'
import { ReinitialiserMotDePassePage } from '@/features/auth/pages/ReinitialiserMotDePassePage'
import { UserProfilePage } from '@/features/auth/pages/UserProfilePage'
import { DashboardPage } from '@/features/dashboard/pages/DashboardPage'
import { JournalActivitePage } from '@/features/dashboard/pages/JournalActivitePage'
import { AnciensReinscritsPage } from '@/features/dashboard/pages/AnciensReinscritsPage'
import { PersonnelListPage } from '@/features/personnel/pages/PersonnelListPage'
import { PersonnelFormPage } from '@/features/personnel/pages/PersonnelFormPage'
import { PersonnelDetailPage } from '@/features/personnel/pages/PersonnelDetailPage'
import { ListeEnseignantPersonnaliseePage } from '@/features/personnel/pages/ListeEnseignantPersonnaliseePage'
import { SuiviActivitePage } from '@/features/personnel/pages/SuiviActivitePage'
import { DepartementsPage } from '@/features/personnel/pages/DepartementsPage'
import { DepartementDetailPage } from '@/features/personnel/pages/DepartementDetailPage'
import { AssignMatieresDepartementPage } from '@/features/personnel/pages/AssignMatieresDepartementPage'
import { FonctionsReferentielPage } from '@/features/personnel/pages/FonctionsReferentielPage'
import { FonctionReferentielDetailPage } from '@/features/personnel/pages/FonctionReferentielDetailPage'
import { BanquesPage } from '@/features/personnel/pages/BanquesPage'
import { ReglesValidationSeancePage } from '@/features/personnel/pages/ReglesValidationSeancePage'
import { BanqueDetailPage } from '@/features/personnel/pages/BanqueDetailPage'
import { ClassesListPage } from '@/features/classes/pages/ClassesListPage'
import { ClasseDetailPage } from '@/features/classes/pages/ClasseDetailPage'
import { ListePersonnaliseePage } from '@/features/classes/listePersonnalisee/ListePersonnaliseePage'
import { ConseilClassePage } from '@/features/conseilClasse/pages/ConseilClassePage'
import { ArchivesPage } from '@/features/archives/pages/ArchivesPage'
import { ArchiveClassePage } from '@/features/archives/pages/ArchiveClassePage'
import { QrCodesPage } from '@/features/classes/pages/QrCodesPage'
import { AnnoncesPage } from '@/features/annonces/pages/AnnoncesPage'
import { BibliothequePage } from '@/features/bibliotheque/pages/BibliothequePage'
import { ParentBibliothequePage } from '@/features/parent/pages/ParentBibliothequePage'
import { MaBibliothequePage } from '@/features/mon-espace/pages/MaBibliothequePage'
import { MaClassePage } from '@/features/classes/pages/MaClassePage'
import { MesAttributionsPage } from '@/features/classes/pages/MesAttributionsPage'
import { SousSystemesListPage } from '@/features/classes/sous-systemes/SousSystemesListPage'
import { ElevesListPage } from '@/features/eleves/pages/ElevesListPage'
import { ElevesDoublonsPage } from '@/features/eleves/pages/ElevesDoublonsPage'
import { ElevesSansClassePage } from '@/features/eleves/pages/ElevesSansClassePage'
import { EleveRapportsPage } from '@/features/eleves/pages/EleveRapportsPage'
import { EleveDetailPage } from '@/features/eleves/pages/EleveDetailPage'
import { EleveInscriptionPage } from '@/features/eleves/pages/EleveInscriptionPage'
import { EleveTransfertsPage } from '@/features/eleves/pages/EleveTransfertsPage'
import { TuteurEditPage } from '@/features/eleves/pages/TuteurEditPage'
import { MatriculesNationauxPage } from '@/features/matriculesNationaux/pages/MatriculesNationauxPage'
import { MatieresPage } from '@/features/pedagogie/pages/MatieresPage'
import { CompetencesPage } from '@/features/pedagogie/pages/CompetencesPage'
import { AppreciationsPage } from '@/features/primaire/pages/AppreciationsPage'
import { MatiereFormPage } from '@/features/pedagogie/pages/MatiereFormPage'
import { SanctionsPage } from '@/features/discipline/pages/SanctionsPage'
import { AvisFormPage } from '@/features/avis/pages/AvisFormPage'
import { AvisAdminPage } from '@/features/avis/pages/AvisAdminPage'
import { RevendicationsPage } from '@/features/revendications/pages/RevendicationsPage'
import { InfirmeriePage } from '@/features/infirmerie/pages/InfirmeriePage'
import { PatientInfirmeriePage } from '@/features/infirmerie/pages/PatientInfirmeriePage'
import { VisiteInfirmerieFormPage } from '@/features/infirmerie/pages/VisiteInfirmerieFormPage'
import { BusVehiculesPage } from '@/features/bus/pages/BusVehiculesPage'
import { BusVehiculeDepensesPage } from '@/features/bus/pages/BusVehiculeDepensesPage'
import { BusTrajetsPage } from '@/features/bus/pages/BusTrajetsPage'
import { BusTrajetDetailPage } from '@/features/bus/pages/BusTrajetDetailPage'
import { BusArretsPage } from '@/features/bus/pages/BusArretsPage'
import { BusAffectationsPage } from '@/features/bus/pages/BusAffectationsPage'
import { BusListePersonnaliseePage } from '@/features/bus/pages/BusListePersonnaliseePage'
import { BusSouscriptionPage } from '@/features/bus/pages/BusSouscriptionPage'
import { BusPaiementPage } from '@/features/bus/pages/BusPaiementPage'
import { ChauffeurDashboardPage } from '@/features/chauffeur/pages/ChauffeurDashboardPage'
import { ChauffeurItinerairePage } from '@/features/chauffeur/pages/ChauffeurItinerairePage'
import { ChauffeurElevesPage } from '@/features/chauffeur/pages/ChauffeurElevesPage'
import { BusRemplacementsPage } from '@/features/chauffeur/pages/BusRemplacementsPage'
import { PhotosExamenPage } from '@/features/identification/pages/PhotosExamenPage'
import { IdentificationClassePage } from '@/features/identification/pages/IdentificationClassePage'
import { StatsPedagogiquesPage } from '@/features/statistiques/pages/StatsPedagogiquesPage'
import { StatsDisciplinairesPage } from '@/features/statistiques/pages/StatsDisciplinairesPage'
import { PalmaresPage } from '@/features/resultats/pages/PalmaresPage'
import { BulletinsPage } from '@/features/resultats/pages/BulletinsPage'
import { VerificationBulletinPage } from '@/features/resultats/pages/VerificationBulletinPage'
import { VerificationVersementPage } from '@/features/finance/pages/VerificationVersementPage'
import { VerificationVersementBusPage } from '@/features/bus/pages/VerificationVersementBusPage'
import { RemplissagePage } from '@/features/resultats/pages/RemplissagePage'
import { SuiviSaisiesPage } from '@/features/resultats/pages/SuiviSaisiesPage'
import { ImportExportEnseignantPage } from '@/features/resultats/pages/ImportExportEnseignantPage'
import { EmploiDuTempsPage } from '@/features/emploiDuTemps/pages/EmploiDuTempsPage'
import { VerificationEmploiDuTempsPage } from '@/features/emploiDuTemps/pages/VerificationEmploiDuTempsPage'
import { SeancesPage } from '@/features/emploiDuTemps/pages/SeancesPage'
import { AppelPage } from '@/features/emploiDuTemps/pages/AppelPage'
import { IdentificationPage } from '@/features/identification/pages/IdentificationPage'
import { NiveauxScolairesPage } from '@/features/primaire/pages/NiveauxScolairesPage'
import { NiveauScolaireDetailPage } from '@/features/primaire/pages/NiveauScolaireDetailPage'
import { NiveauxListPage } from '@/features/niveaux/pages/NiveauxListPage'
import { ProgressionPage } from '@/features/progression/pages/ProgressionPage'
import { CalendrierScolairePage } from '@/features/progression/pages/CalendrierScolairePage'
import { MaJourneePage } from '@/features/progression/pages/MaJourneePage'
import { JourneeEcolePage } from '@/features/progression/pages/JourneeEcolePage'
import { QrScanPage } from '@/features/progression/pages/QrScanPage'
import { QrScannerPage } from '@/features/progression/pages/QrScannerPage'
import { SettingsPage } from '@/features/settings/pages/SettingsPage'
import { PermissionsPage } from '@/features/permissions/pages/PermissionsPage'
import { ComptesPage } from '@/features/comptes/pages/ComptesPage'
import { JournalAuditPage } from '@/features/audit/pages/JournalAuditPage'
import { CentreDocumentsPage } from '@/features/documents/pages/CentreDocumentsPage'
import { CaissePage } from '@/features/finance/pages/CaissePage'
import { InsolvablesPage } from '@/features/finance/pages/InsolvablesPage'
import { DettesAnterieuresPage } from '@/features/finance/pages/DettesAnterieuresPage'
import { EncaissementPage } from '@/features/finance/pages/EncaissementPage'
import { DepensesPage } from '@/features/finance/pages/DepensesPage'
import { PaiePage } from '@/features/finance/pages/PaiePage'
import { RapportsFinanciersPage } from '@/features/finance/pages/RapportsFinanciersPage'
import { EtatSynthesePage } from '@/features/finance/pages/EtatSynthesePage'
import { TarifsPage } from '@/features/finance/pages/TarifsPage'
import { RemunerationsPage } from '@/features/finance/pages/RemunerationsPage'
import { AvancesSalairePage } from '@/features/finance/pages/AvancesSalairePage'
import { BudgetsPersonnelPage } from '@/features/finance/pages/BudgetsPersonnelPage'
import { RentreeScolairePage } from '@/features/finance/pages/RentreeScolairePage'
import { RapportRentreePage } from '@/features/rapportRentree/pages/RapportRentreePage'
import { RapportTrimestrePage } from '@/features/rapportTrimestre/pages/RapportTrimestrePage'
import { MesAvancesPage } from '@/features/mon-espace/pages/MesAvancesPage'
import { MaPaiePage } from '@/features/mon-espace/pages/MaPaiePage'
import { MesArticlesInventairePage } from '@/features/mon-espace/pages/MesArticlesInventairePage'
import { MonBudgetPage } from '@/features/mon-espace/pages/MonBudgetPage'
import { MesInformationsPage } from '@/features/enseignant/pages/MesInformationsPage'
import { MesMatieresPage } from '@/features/enseignant/pages/MesMatieresPage'
import { RemplirNotesPage } from '@/features/enseignant/pages/RemplirNotesPage'
import { MonDepartementPage } from '@/features/enseignant/pages/MonDepartementPage'
import { MaClasseProfPrincipalPage } from '@/features/enseignant/pages/MaClasseProfPrincipalPage'
import { MesCompetencesPage } from '@/features/enseignant/pages/MesCompetencesPage'
import { RemplirCompetencesPage } from '@/features/enseignant/pages/RemplirCompetencesPage'
import { MonNiveauPage } from '@/features/enseignant/pages/MonNiveauPage'
import { SituationClassesPage } from '@/features/enseignant/pages/SituationClassesPage'
import { InventairePage } from '@/features/inventaire/pages/InventairePage'
import { InfrastructuresPage } from '@/features/infrastructures/pages/InfrastructuresPage'
import { PointDeVentePage } from '@/features/pointDeVente/pages/PointDeVentePage'
import { SessionPage } from '@/features/session/pages/SessionPage'
import { PreinscriptionsAdminPage } from '@/features/eleves/pages/PreinscriptionsAdminPage'
import { PreinscriptionCreerPage } from '@/features/eleves/pages/PreinscriptionCreerPage'
import { PreinscriptionDetailPage } from '@/features/eleves/pages/PreinscriptionDetailPage'
import { ModificationsElevesAdminPage } from '@/features/eleves/pages/ModificationsElevesAdminPage'
import { ComptesParentsPage } from '@/features/eleves/pages/ComptesParentsPage'
import { TuteursDoublonsPage } from '@/features/eleves/pages/TuteursDoublonsPage'
import { AdminParentStatsPage } from '@/features/eleves/pages/AdminParentStatsPage'
import { JustificationsAdminPage } from '@/features/eleves/pages/JustificationsAdminPage'
import { ObservationsAdminPage } from '@/features/eleves/pages/ObservationsAdminPage'
import { ParentLayout } from '@/app/ParentLayout'
import { ParentAccueilPage } from '@/features/parent/pages/ParentAccueilPage'
import { ParentCompleterPage } from '@/features/parent/pages/ParentCompleterPage'
import { ParentEnfantPage } from '@/features/parent/pages/ParentEnfantPage'
import { EleveLayout } from '@/app/EleveLayout'
import { EleveAccueilPage } from '@/features/eleve/pages/EleveAccueilPage'
import { ParentPreinscriptionExistantPage } from '@/features/parent/pages/ParentPreinscriptionExistantPage'
import { ParentPreinscriptionNouveauPage } from '@/features/parent/pages/ParentPreinscriptionNouveauPage'
import { ParentPreinscriptionsListPage } from '@/features/parent/pages/ParentPreinscriptionsListPage'

export const router = createHashRouter([
  { path: '/connexion', element: <LoginPage /> },
  // Mot de passe oublié, réservé au personnel (compte avec e-mail) : demande
  // du code puis saisie du code + nouveau mot de passe. Publiques comme
  // /connexion, aucune session n'existe encore à ce stade.
  { path: '/mot-de-passe-oublie', element: <MotDePasseOubliePage /> },
  { path: '/reinitialiser-mot-de-passe', element: <ReinitialiserMotDePassePage /> },
  // Hors du gabarit applicatif : tant que le mot de passe est provisoire, il
  // n'y a ni menu ni tableau de bord à afficher autour.
  { path: '/mot-de-passe', element: <ChangerMotDePassePage /> },
  // Ouverte en scannant le QR code d'un bulletin : aucune connexion requise,
  // un tiers externe au personnel de l'établissement doit pouvoir y accéder.
  {
    path: '/verification-bulletin/:eleveId/:trimestreId/:signature',
    element: <VerificationBulletinPage />,
  },
  {
    path: '/verification-emploi-du-temps/:classeId/:anneeId/:signature',
    element: <VerificationEmploiDuTempsPage />,
  },
  // Ouverte en scannant le QR code d'un reçu de versement : même principe.
  {
    path: '/verification-versement/:versementId/:signature',
    element: <VerificationVersementPage />,
  },
  // Registre séparé pour le transport scolaire, qui a ses propres reçus.
  {
    path: '/verification-versement-bus/:versementId/:signature',
    element: <VerificationVersementBusPage />,
  },
  {
    path: '/',
    element: (
      <ProtectedRoute>
        <IdleLockGate>
          <DesktopClonageGate>
            <AppLayout />
          </DesktopClonageGate>
        </IdleLockGate>
      </ProtectedRoute>
    ),
    children: [
      { index: true, element: <ProtectedRoute permission="dashboard.view" masquerPourChauffeur><DashboardPage /></ProtectedRoute> },
      { path: 'anciens-reinscrits', element: <ProtectedRoute permission="dashboard.view" masquerPourChauffeur><AnciensReinscritsPage /></ProtectedRoute> },
      { path: 'journal-activite', element: <ProtectedRoute permission="dashboard.view" superAdminOnly><JournalActivitePage /></ProtectedRoute> },
      { path: 'profil', element: <ProtectedRoute><UserProfilePage /></ProtectedRoute> },
      { path: 'avis', element: <ProtectedRoute permission="avis.create"><AvisFormPage /></ProtectedRoute> },
      { path: 'avis/recus', element: <ProtectedRoute permission="avis.view"><AvisAdminPage /></ProtectedRoute> },
      { path: 'personnel', element: <ProtectedRoute permission="personnel.view" masquerPourEnseignant><PersonnelListPage /></ProtectedRoute> },
      { path: 'personnel/nouveau', element: <ProtectedRoute permission="personnel.create"><PersonnelFormPage /></ProtectedRoute> },
      { path: 'personnel/:id/edit', element: <ProtectedRoute permission="personnel.update"><PersonnelFormPage /></ProtectedRoute> },
      { path: 'personnel/suivi-activite', element: <ProtectedRoute permission="personnel.view" masquerPourEnseignant><SuiviActivitePage /></ProtectedRoute> },
      { path: 'personnel/liste-personnalisee', element: <ProtectedRoute permission="personnel.view" masquerPourEnseignant><ListeEnseignantPersonnaliseePage /></ProtectedRoute> },
      { path: 'personnel/:id', element: <ProtectedRoute permission="personnel.view"><PersonnelDetailPage /></ProtectedRoute> },
      { path: 'fonctions-referentiel', element: <ProtectedRoute superAdminOnly><FonctionsReferentielPage /></ProtectedRoute> },
      { path: 'fonctions-referentiel/:id', element: <ProtectedRoute superAdminOnly><FonctionReferentielDetailPage /></ProtectedRoute> },
      { path: 'banques', element: <ProtectedRoute superAdminOnly><BanquesPage /></ProtectedRoute> },
      { path: 'banques/:id', element: <ProtectedRoute superAdminOnly><BanqueDetailPage /></ProtectedRoute> },
      { path: 'regles-validation-seance', element: <ProtectedRoute superAdminOnly><ReglesValidationSeancePage /></ProtectedRoute> },
      { path: 'departements', element: <ProtectedRoute permission="personnel.view" masquerPourEnseignant><DepartementsPage /></ProtectedRoute> },
      { path: 'departements/:id', element: <ProtectedRoute permission="personnel.view"><DepartementDetailPage /></ProtectedRoute> },
      { path: 'departements-matieres', element: <ProtectedRoute permission="matieres.update"><AssignMatieresDepartementPage /></ProtectedRoute> },
      { path: 'niveaux', element: <ProtectedRoute permission="pedagogie.view" masquerPourEnseignant><NiveauxScolairesPage /></ProtectedRoute> },
      { path: 'niveaux/:id', element: <ProtectedRoute permission="pedagogie.view"><NiveauScolaireDetailPage /></ProtectedRoute> },
      { path: 'niveaux-globaux', element: <ProtectedRoute permission="niveaux.view"><NiveauxListPage /></ProtectedRoute> },
      { path: 'classes', element: <ProtectedRoute permission="classes.view" masquerPourTitulaire><ClassesListPage /></ProtectedRoute> },
      { path: 'classes/liste-personnalisee', element: <ProtectedRoute permission="classes.view" masquerPourTitulaire masquerPourEnseignant><ListePersonnaliseePage /></ProtectedRoute> },
      { path: 'classes/:id', element: <ProtectedRoute permission="classes.view" masquerPourTitulaire><ClasseDetailPage /></ProtectedRoute> },
      { path: 'classes/:id/liste-personnalisee', element: <ProtectedRoute permission="classes.view" masquerPourTitulaire><ListePersonnaliseePage /></ProtectedRoute> },
      { path: 'conseil-classe/:classeId', element: <ProtectedRoute permission="conseil_classe.view"><ConseilClassePage /></ProtectedRoute> },
      { path: 'archives', element: <ProtectedRoute permission="conseil_classe.view"><ArchivesPage /></ProtectedRoute> },
      { path: 'archives/:anneeId/classes/:classeId', element: <ProtectedRoute permission="conseil_classe.view"><ArchiveClassePage /></ProtectedRoute> },
      { path: 'ma-classe', element: <ProtectedRoute permission="classes.view" enseignantOnly><MaClassePage /></ProtectedRoute> },
      // Ses propres responsabilités : aucun privilège à exiger, l'écran ne
      // montre que ce qui a été confié au compte connecté.
      { path: 'mes-attributions', element: <ProtectedRoute><MesAttributionsPage /></ProtectedRoute> },
      { path: 'sous-systemes', element: <ProtectedRoute permission="sous_systemes.view"><SousSystemesListPage /></ProtectedRoute> },
      { path: 'eleves', element: <ProtectedRoute permission="eleves.view" masquerPourTitulaire masquerPourVendeur><ElevesListPage /></ProtectedRoute> },
      { path: 'eleves/doublons', element: <ProtectedRoute permission="eleves.fusionner" masquerPourTitulaire><ElevesDoublonsPage /></ProtectedRoute> },
      { path: 'eleves/sans-classe', element: <ProtectedRoute permission="eleves.view" masquerPourTitulaire masquerPourVendeur><ElevesSansClassePage /></ProtectedRoute> },
      { path: 'eleves/rapports', element: <ProtectedRoute permission="eleves.view" masquerPourTitulaire masquerPourVendeur><EleveRapportsPage /></ProtectedRoute> },
      { path: 'eleves/:id', element: <ProtectedRoute permission="eleves.view" masquerPourTitulaire masquerPourVendeur><EleveDetailPage /></ProtectedRoute> },
      { path: 'eleves/nouveau', element: <ProtectedRoute permission="eleves.create" masquerPourTitulaire><EleveInscriptionPage /></ProtectedRoute> },
      { path: 'eleves/transferts', element: <ProtectedRoute permission="eleves.transferer" masquerPourTitulaire><EleveTransfertsPage /></ProtectedRoute> },
      { path: 'eleves/:id/edit', element: <ProtectedRoute permission="eleves.update" masquerPourTitulaire><EleveInscriptionPage /></ProtectedRoute> },
      { path: 'eleves/:id/tuteur', element: <ProtectedRoute permission="eleves.update" masquerPourTitulaire><TuteurEditPage /></ProtectedRoute> },
      { path: 'matricules-nationaux', element: <ProtectedRoute permission="eleves.view" masquerPourTitulaire masquerPourEnseignant masquerPourVendeur><MatriculesNationauxPage /></ProtectedRoute> },
      { path: 'matieres', element: <ProtectedRoute permission="pedagogie.view" masquerPourTitulaire masquerPourEnseignant><MatieresPage /></ProtectedRoute> },
      { path: 'competences', element: <ProtectedRoute permission="pedagogie.view" masquerPourTitulaire><CompetencesPage /></ProtectedRoute> },
      { path: 'appreciations', element: <ProtectedRoute permission="pedagogie.view" masquerPourTitulaire><AppreciationsPage /></ProtectedRoute> },
      { path: 'matieres/nouvelle', element: <ProtectedRoute permission="matieres.create" masquerPourTitulaire><MatiereFormPage /></ProtectedRoute> },
      { path: 'matieres/:id/edit', element: <ProtectedRoute permission="matieres.update" masquerPourTitulaire><MatiereFormPage /></ProtectedRoute> },
      { path: 'sanctions', element: <ProtectedRoute permission="discipline.view"><SanctionsPage /></ProtectedRoute> },
      { path: 'revendications', element: <ProtectedRoute permission="revendications.view" masquerPourEnseignant><RevendicationsPage /></ProtectedRoute> },
      { path: 'infirmerie', element: <ProtectedRoute permission="infirmerie.view"><InfirmeriePage /></ProtectedRoute> },
      { path: 'infirmerie/patients/:eleveId', element: <ProtectedRoute permission="infirmerie.view"><PatientInfirmeriePage /></ProtectedRoute> },
      { path: 'infirmerie/nouvelle', element: <ProtectedRoute permission="infirmerie.create"><VisiteInfirmerieFormPage /></ProtectedRoute> },
      { path: 'infirmerie/:id/edit', element: <ProtectedRoute permission="infirmerie.update"><VisiteInfirmerieFormPage /></ProtectedRoute> },
      { path: 'bus/vehicules', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusVehiculesPage /></ProtectedRoute> },
      { path: 'transport/vehicules/:id/depenses', element: <ProtectedRoute permission="bus.view" masquerPourChauffeur><BusVehiculeDepensesPage /></ProtectedRoute> },
      { path: 'bus/trajets', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusTrajetsPage /></ProtectedRoute> },
      { path: 'bus/trajets/:id', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusTrajetDetailPage /></ProtectedRoute> },
      { path: 'bus/arrets', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusArretsPage /></ProtectedRoute> },
      { path: 'bus/eleves', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusAffectationsPage /></ProtectedRoute> },
      { path: 'bus/liste-personnalisee', element: <ProtectedRoute permission="bus.view" masquerPourEnseignant masquerPourChauffeur><BusListePersonnaliseePage /></ProtectedRoute> },
      { path: 'bus/souscription', element: <ProtectedRoute permission="bus.souscrire" masquerPourChauffeur><BusSouscriptionPage /></ProtectedRoute> },
      { path: 'bus/souscription/:eleveId', element: <ProtectedRoute permission="bus.souscrire" masquerPourChauffeur><BusSouscriptionPage /></ProtectedRoute> },
      { path: 'bus/affectations/:affectationId/paiements', element: <ProtectedRoute permission="bus.view" masquerPourChauffeur><BusPaiementPage /></ProtectedRoute> },
      // Relais d'itinéraire : la direction confie le circuit d'un chauffeur
      // empêché à un autre — cf. BusRemplacementController.
      { path: 'bus/remplacements', element: <ProtectedRoute permission="bus.remplacement" masquerPourEnseignant masquerPourChauffeur><BusRemplacementsPage /></ProtectedRoute> },
      /*
       * Espace chauffeur : sa tournée, bornée côté API à ses propres véhicules
       * (cf. ChauffeurService). `chauffeurOnly` ferme ces écrans aux autres
       * comptes qui portent `bus.view` sans conduire (économat, direction) —
       * leur transport à eux, c'est la flotte entière, pas une tournée.
       */
      { path: 'chauffeur', element: <ProtectedRoute permission="bus.view" chauffeurOnly><ChauffeurDashboardPage /></ProtectedRoute> },
      { path: 'chauffeur/itineraire', element: <ProtectedRoute permission="bus.view" chauffeurOnly><ChauffeurItinerairePage /></ProtectedRoute> },
      { path: 'chauffeur/eleves', element: <ProtectedRoute permission="bus.view" chauffeurOnly><ChauffeurElevesPage /></ProtectedRoute> },
      { path: 'palmares', element: <ProtectedRoute permission="bulletins.view"><PalmaresPage /></ProtectedRoute> },
      { path: 'bulletins', element: <ProtectedRoute permission="bulletins.view"><BulletinsPage /></ProtectedRoute> },
      { path: 'remplissage', element: <ProtectedRoute permission="notes.view"><RemplissagePage /></ProtectedRoute> },
      { path: 'suivi-saisies', element: <ProtectedRoute permission="pedagogie.suivi_saisies"><SuiviSaisiesPage /></ProtectedRoute> },
      { path: 'import-export-enseignant', element: <ProtectedRoute permission="pedagogie.suivi_saisies"><ImportExportEnseignantPage /></ProtectedRoute> },
      { path: 'stats-pedagogiques', element: <ProtectedRoute permission="bulletins.view" masquerPourEnseignant><StatsPedagogiquesPage /></ProtectedRoute> },
      { path: 'stats-disciplinaires', element: <ProtectedRoute permission="bulletins.view"><StatsDisciplinairesPage /></ProtectedRoute> },
      { path: 'emploi-du-temps', element: <ProtectedRoute permission="emploi_du_temps.view"><EmploiDuTempsPage /></ProtectedRoute> },
      { path: 'seances', element: <ProtectedRoute permission="emploi_du_temps.view" masquerPourEnseignant><SeancesPage /></ProtectedRoute> },
      { path: 'seances/:id/appel', element: <ProtectedRoute permission="appel.saisir"><AppelPage /></ProtectedRoute> },
      { path: 'codes-qr', element: <ProtectedRoute permission="emploi_du_temps.update"><QrCodesPage /></ProtectedRoute> },
      { path: 'annonces', element: <ProtectedRoute permission="annonces.view"><AnnoncesPage /></ProtectedRoute> },
      { path: 'bibliotheque', element: <ProtectedRoute permission="bibliotheque.view" masquerPourEnseignant><BibliothequePage /></ProtectedRoute> },
      { path: 'progression', element: <ProtectedRoute permission="notes.view" enseignantPrimaireOnly><ProgressionPage /></ProtectedRoute> },
      { path: 'progression/calendrier', element: <ProtectedRoute permission="pedagogie.view" masquerPourEnseignant><CalendrierScolairePage /></ProtectedRoute> },
      { path: 'progression/classes/:classeId', element: <ProtectedRoute permission="notes.view" enseignantPrimaireOnly><ProgressionPage /></ProtectedRoute> },
      { path: 'progression/matieres/:classeMatiereId', element: <ProtectedRoute permission="notes.view" enseignantPrimaireOnly><ProgressionPage /></ProtectedRoute> },
      { path: 'ma-journee', element: <ProtectedRoute permission="appel.saisir" enseignantOnly><MaJourneePage /></ProtectedRoute> },
      { path: 'journee-ecole', element: <ProtectedRoute permission="personnel.view" masquerPourEnseignant><JourneeEcolePage /></ProtectedRoute> },
      { path: 'scanner-qr', element: <ProtectedRoute permission="appel.saisir"><QrScannerPage /></ProtectedRoute> },
      {
        path: 'qr/:token',
        // Un censeur ou un admin peut aussi scanner pour dépanner une classe —
        // le service `peutIntervenir()` les autorise déjà, la route ne doit
        // pas les bloquer avant même d'y arriver.
        element: <ProtectedRoute permission="appel.saisir"><QrScanPage /></ProtectedRoute>,
      },
      { path: 'identification', element: <ProtectedRoute permissions={['identification.view', 'classes.view', 'eleves.view']} masquerPourTitulaire masquerPourEnseignantOrdinaire masquerPourVendeur><IdentificationPage /></ProtectedRoute> },
      { path: 'identification/classes/:classeId', element: <ProtectedRoute permissions={['identification.view', 'classes.view', 'eleves.view']} masquerPourTitulaire masquerPourVendeur><IdentificationClassePage /></ProtectedRoute> },
      { path: 'photos-examen', element: <ProtectedRoute permissions={['identification.view', 'classes.view', 'eleves.view']} masquerPourTitulaire masquerPourEnseignantOrdinaire masquerPourVendeur><PhotosExamenPage /></ProtectedRoute> },
      { path: 'session', element: <ProtectedRoute permission="annees_scolaires.view"><SessionPage /></ProtectedRoute> },
      { path: 'caisse', element: <ProtectedRoute permission="finance.view" financesEcole><CaissePage /></ProtectedRoute> },
      { path: 'caisse/insolvables', element: <ProtectedRoute permission="finance.view" financesEcole><InsolvablesPage /></ProtectedRoute> },
      { path: 'caisse/dettes-anterieures', element: <ProtectedRoute permission="finance.view" financesEcole><DettesAnterieuresPage /></ProtectedRoute> },
      { path: 'caisse/encaisser/:eleveId', element: <ProtectedRoute permission="finance.encaisser"><EncaissementPage /></ProtectedRoute> },
      { path: 'tarifs', element: <ProtectedRoute permission="finance.view" financesEcole><TarifsPage /></ProtectedRoute> },
      { path: 'depenses', element: <ProtectedRoute permission="finance.view" financesEcole><DepensesPage /></ProtectedRoute> },
      { path: 'salaires', element: <ProtectedRoute permission="finance.paie"><RemunerationsPage /></ProtectedRoute> },
      { path: 'paie', element: <ProtectedRoute permission="finance.paie"><PaiePage /></ProtectedRoute> },
      { path: 'avances-salaire', element: <ProtectedRoute permission="finance.paie"><AvancesSalairePage /></ProtectedRoute> },
      { path: 'budgets-personnel', element: <ProtectedRoute permission="finance.budget"><BudgetsPersonnelPage /></ProtectedRoute> },
      { path: 'rapports-financiers', element: <ProtectedRoute permission="finance.rapports"><RapportsFinanciersPage /></ProtectedRoute> },
      { path: 'etat-synthese', element: <ProtectedRoute permission="finance.rapports"><EtatSynthesePage /></ProtectedRoute> },
      { path: 'rentree-scolaire', element: <ProtectedRoute permission="finance.rapports"><RentreeScolairePage /></ProtectedRoute> },
      // Libre-service de l'agent sur ses propres avances : aucun privilège de
      // gestion, la seule fiche personnel suffit.
      { path: 'mes-avances', element: <ProtectedRoute personnelOnly><MesAvancesPage /></ProtectedRoute> },
      { path: 'ma-paie', element: <ProtectedRoute personnelOnly><MaPaiePage /></ProtectedRoute> },
      { path: 'mes-articles-inventaire', element: <ProtectedRoute personnelOnly><MesArticlesInventairePage /></ProtectedRoute> },
      { path: 'mon-budget', element: <ProtectedRoute personnelOnly masquerPourEnseignant><MonBudgetPage /></ProtectedRoute> },
      { path: 'ma-bibliotheque', element: <ProtectedRoute personnelOnly><MaBibliothequePage /></ProtectedRoute> },
      // Espace enseignant : fiche personnelle, rémunération et matières
      // enseignées, en libre-service — cf. EnseignantController.
      { path: 'enseignant/mes-informations', element: <ProtectedRoute enseignantOnly><MesInformationsPage /></ProtectedRoute> },
      { path: 'enseignant/mes-matieres', element: <ProtectedRoute enseignantOnly permission="notes.view"><MesMatieresPage /></ProtectedRoute> },
      {
        path: 'enseignant/mes-matieres/:classeMatiereId/notes',
        element: <ProtectedRoute enseignantOnly permission="notes.create"><RemplirNotesPage /></ProtectedRoute>,
      },
      {
        path: 'enseignant/mon-departement',
        element: <ProtectedRoute enseignantOnly chefDepartementOnly><MonDepartementPage /></ProtectedRoute>,
      },
      {
        path: 'enseignant/ma-classe-prof-principal',
        element: <ProtectedRoute enseignantOnly professeurPrincipalOnly><MaClasseProfPrincipalPage /></ProtectedRoute>,
      },
      { path: 'enseignant/mes-competences', element: <ProtectedRoute enseignantOnly permission="notes.view"><MesCompetencesPage /></ProtectedRoute> },
      {
        path: 'enseignant/mes-competences/:classeCompetenceId/notes',
        element: <ProtectedRoute enseignantOnly permission="notes.create"><RemplirCompetencesPage /></ProtectedRoute>,
      },
      // Insolvables et élèves du bus de mes classes, sans montant.
      { path: 'enseignant/situation-classes', element: <ProtectedRoute enseignantOnly permission="eleves.situation"><SituationClassesPage /></ProtectedRoute> },
      {
        path: 'enseignant/mon-niveau',
        element: <ProtectedRoute enseignantOnly animateurNiveauOnly><MonNiveauPage /></ProtectedRoute>,
      },
      { path: 'inventaire', element: <ProtectedRoute permission="inventaire.view"><InventairePage /></ProtectedRoute> },
      { path: 'infrastructures', element: <ProtectedRoute permission="infrastructures.view"><InfrastructuresPage /></ProtectedRoute> },
      { path: 'point-de-vente', element: <ProtectedRoute permission="point_de_vente.view"><PointDeVentePage /></ProtectedRoute> },
      { path: 'permissions', element: <ProtectedRoute superAdminOnly><PermissionsPage /></ProtectedRoute> },
      { path: 'comptes', element: <ProtectedRoute superAdminOnly><ComptesPage /></ProtectedRoute> },
      { path: 'journal-audit', element: <ProtectedRoute superAdminOnly><JournalAuditPage /></ProtectedRoute> },
      { path: 'documents', element: <ProtectedRoute superAdminOnly><CentreDocumentsPage /></ProtectedRoute> },
      { path: 'utilisation-plateforme', element: <ProtectedRoute permission="tuteurs.view"><AdminParentStatsPage /></ProtectedRoute> },
      { path: 'parametres', element: <ProtectedRoute permission="parametres.update"><SettingsPage /></ProtectedRoute> },
      { path: 'rapport-rentree', element: <ProtectedRoute permission="rapport_rentree.view"><RapportRentreePage /></ProtectedRoute> },
      { path: 'rapport-trimestre', element: <ProtectedRoute permission="rapport_trimestre.view"><RapportTrimestrePage /></ProtectedRoute> },
      { path: 'preinscriptions', element: <ProtectedRoute permission="preinscriptions.view"><PreinscriptionsAdminPage /></ProtectedRoute> },
      { path: 'preinscriptions/nouvelle', element: <ProtectedRoute permission="preinscriptions.create"><PreinscriptionCreerPage /></ProtectedRoute> },
      { path: 'preinscriptions/:id', element: <ProtectedRoute permission="preinscriptions.view"><PreinscriptionDetailPage /></ProtectedRoute> },
      { path: 'modifications-eleves', element: <ProtectedRoute permission="modifications_eleves.view"><ModificationsElevesAdminPage /></ProtectedRoute> },
      { path: 'comptes-parents', element: <ProtectedRoute permission="tuteurs.view"><ComptesParentsPage /></ProtectedRoute> },
      { path: 'comptes-parents/doublons', element: <ProtectedRoute permission="tuteurs.fusionner"><TuteursDoublonsPage /></ProtectedRoute> },
      { path: 'statistiques-parent', element: <ProtectedRoute permission="tuteurs.view"><AdminParentStatsPage /></ProtectedRoute> },
      { path: 'justifications', element: <ProtectedRoute permission="justifications.view" masquerPourEnseignant><JustificationsAdminPage /></ProtectedRoute> },
      { path: 'observations', element: <ProtectedRoute permission="observations.view"><ObservationsAdminPage /></ProtectedRoute> },
    ],
  },
  // Portail parent : coquille et permissions distinctes du personnel (cf.
  // ParentLayout et ProtectedRoute#parentOnly) — un parent n'a que ses
  // propres enfants à voir, jamais le menu de l'établissement.
  {
    path: '/parent',
    element: (
      <ProtectedRoute parentOnly>
        <ParentLayout />
      </ProtectedRoute>
    ),
    children: [
      { index: true, element: <ParentAccueilPage /> },
      { path: 'annonces', element: <AnnoncesPage /> },
      { path: 'bibliotheque', element: <ParentBibliothequePage /> },
      { path: 'completer', element: <ParentCompleterPage /> },
      { path: 'enfants/:id', element: <ParentEnfantPage /> },
      { path: 'preinscription/nouveau', element: <ParentPreinscriptionNouveauPage /> },
      { path: 'preinscription/existant/:eleveId', element: <ParentPreinscriptionExistantPage /> },
      { path: 'preinscriptions', element: <ParentPreinscriptionsListPage /> },
      { path: 'profil', element: <UserProfilePage /> },
    ],
  },
  // Portail élève : même principe que le portail parent, mais un seul
  // dossier à consulter (le sien) et pas de démarche à initier — cf.
  // EleveLayout et ProtectedRoute#eleveOnly.
  {
    path: '/eleve',
    element: (
      <ProtectedRoute eleveOnly>
        <EleveLayout />
      </ProtectedRoute>
    ),
    children: [
      { index: true, element: <EleveAccueilPage /> },
      { path: 'annonces', element: <AnnoncesPage /> },
      { path: 'profil', element: <UserProfilePage /> },
    ],
  },
])

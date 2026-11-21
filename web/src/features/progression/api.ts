import { http } from "@/shared/lib/http";
import { telechargerFichier } from "@/shared/lib/download";
import type { ApiResponse } from "@/shared/types/api";

export type TypeItem = "module" | "chapitre" | "lecon";

export type Cycle = "primaire" | "secondaire";

/**
 * Champs de la fiche, communs aux deux gabarits de l'établissement — un pour
 * maternelle/primaire, un pour le secondaire. `competence` (Competency)
 * n'existe que sur le premier, `teaching_learning_strategies`
 * (Teaching / Strategy) que sur le second : l'écran n'affiche que la colonne
 * pertinente pour le cycle de l'affectation, mais les deux voyagent sur le
 * même objet côté API.
 */
export interface FicheLecon {
  topic?: string | null;
  sous_topic?: string | null;
  competence?: string | null;
  expected_learning_outcomes?: string | null;
  entry_behaviour?: string | null;
  teaching_aids?: string | null;
  teaching_learning_strategies?: string | null;
  facilitators_activities?: string | null;
  learners_activities?: string | null;
  assessment?: string | null;
  assignment?: string | null;
  remarks?: string | null;
}

/** Repères de la ligne : Week, Date Planned, Date Taught, Duration/Periods. */
export interface CalendrierLecon {
  semaine?: string | null;
  date_prevue?: string | null;
  date_realisee?: string | null;
  duree?: string | null;
}

/** Un élément du programme peut en contenir d'autres : modules → chapitres → leçons. */
export interface ProgressionItem extends FicheLecon, CalendrierLecon {
  id?: number;
  type: TypeItem;
  titre: string;
  description?: string | null;
  sequence_id?: number | null;
  duree_prevue?: number | null;
  // Valeurs des colonnes libres de la matière, indexées par l'id de la colonne.
  colonnes_libres?: Record<string, string | null>;
  a_preparation?: boolean | null;
  sequence?: {
    id: number;
    libelle: string;
    trimestre: string | null;
    numero: number;
  } | null;
  traitee?: boolean | null;
  seances_count?: number;
  enfants: ProgressionItem[];
}

/** Colonne libre de la fiche — jusqu'à dix par matière/classe. */
export interface ProgressionColonneDef {
  id: number;
  libelle: string;
  ordre: number;
}

export interface Programme {
  classe: { id: number; nom: string };
  matiere: { id: number; nom: string };
  items: ProgressionItem[];
  colonnes: ProgressionColonneDef[];
  cycle: Cycle;
  // Cartouche du gabarit secondaire ; toujours présents mais sans objet côté primaire.
  departement: string | null;
  specialite: string | null;
  module_competence: string | null;
  lecons: number;
  traitees: number;
  taux: number;
  // BUG1 : vraie si cette fiche est commune à toutes les classes où
  // l'enseignant donne cette matière à ce niveau, plutôt que propre à cette
  // seule affectation.
  progression_partagee?: boolean;
}

export async function fetchProgramme(
  classeMatiereId: number,
): Promise<Programme> {
  const { data } = await http.get<ApiResponse<Programme>>(
    `/classe-matieres/${classeMatiereId}/progression`,
  );
  return data.data;
}

export async function enregistrerProgramme(
  classeMatiereId: number,
  items: ProgressionItem[],
): Promise<Programme> {
  const { data } = await http.put<ApiResponse<Programme>>(
    `/classe-matieres/${classeMatiereId}/progression`,
    { items },
  );
  return data.data;
}

export interface CartouchePayload {
  specialite?: string | null;
  module_competence?: string | null;
}

export async function enregistrerCartouche(
  classeMatiereId: number,
  payload: CartouchePayload,
): Promise<
  Pick<Programme, "departement" | "specialite" | "module_competence">
> {
  const { data } = await http.put<
    ApiResponse<
      Pick<Programme, "departement" | "specialite" | "module_competence">
    >
  >(`/classe-matieres/${classeMatiereId}/progression/cartouche`, payload);
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Colonnes libres                                                     */
/* ------------------------------------------------------------------ */

export async function fetchProgressionColonnes(
  classeMatiereId: number,
): Promise<ProgressionColonneDef[]> {
  const { data } = await http.get<ApiResponse<ProgressionColonneDef[]>>(
    `/classe-matieres/${classeMatiereId}/progression-colonnes`,
  );
  return data.data;
}

export async function enregistrerProgressionColonnes(
  classeMatiereId: number,
  colonnes: { id?: number; libelle: string }[],
): Promise<ProgressionColonneDef[]> {
  const { data } = await http.put<ApiResponse<ProgressionColonneDef[]>>(
    `/classe-matieres/${classeMatiereId}/progression-colonnes`,
    { colonnes },
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Import de la feuille de progression de l'établissement              */
/* ------------------------------------------------------------------ */

/** Ce que l'import a fait du fichier, ligne par ligne. */
export interface ResultatImport extends Programme {
  creees: number;
  completees: number;
  ignorees: number;
}

export async function importerProgression(
  classeMatiereId: number,
  fichier: File,
): Promise<ResultatImport> {
  const corps = new FormData();
  corps.append("fichier", fichier);

  const { data } = await http.post<ApiResponse<ResultatImport>>(
    `/classe-matieres/${classeMatiereId}/progression/import`,
    corps,
  );
  return data.data;
}

/**
 * Fiche de progression en PDF, A4 paysage.
 *
 * L'API exige un Bearer token, impossible via un simple lien <a href> : on
 * ouvre un onglet vide tout de suite (dans le geste utilisateur, pour éviter
 * le blocage de pop-up), puis on y charge le PDF récupéré en blob.
 */
export async function ouvrirFicheProgressionPdf(
  classeMatiereId: number,
): Promise<void> {
  const fenetre = window.open("", "_blank");

  const response = await http.get(
    `/classe-matieres/${classeMatiereId}/progression/pdf`,
    {
      responseType: "blob",
    },
  );

  const blobUrl = URL.createObjectURL(response.data as Blob);

  if (fenetre) {
    fenetre.location.href = blobUrl;
  } else {
    window.open(blobUrl, "_blank");
  }
}

export async function ouvrirFichesProgressionClassePdf(classeId: number): Promise<void> {
  const fenetre = window.open("", "_blank");
  const response = await http.get(`/classes/${classeId}/progression/pdf`, {
    responseType: "blob",
  });
  const blobUrl = URL.createObjectURL(response.data as Blob);

  if (fenetre) {
    fenetre.location.href = blobUrl;
  } else {
    window.open(blobUrl, "_blank");
  }

  window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000);
}

export interface TauxMatiere {
  classe_matiere_id: number;
  matiere_id: number;
  matiere: string;
  enseignant: string | null;
  lecons: number;
  traitees: number;
  taux: number;
}

export interface TauxClasse {
  classe_id: number;
  classe: string;
  niveau: string | null;
  lecons: number;
  traitees: number;
  taux: number;
  matieres: TauxMatiere[];
}

export async function fetchProgressionEtablissement(): Promise<TauxClasse[]> {
  const { data } = await http.get<ApiResponse<TauxClasse[]>>("/progression");
  return data.data;
}

export async function fetchProgressionClasse(
  classeId: number,
): Promise<TauxMatiere[]> {
  const { data } = await http.get<ApiResponse<TauxMatiere[]>>(
    `/classes/${classeId}/progression`,
  );
  return data.data;
}

export interface RegleCalendrier {
  id: number;
  date: string;
  est_ouvert: boolean;
  motif: string | null;
  classe_id: number | null;
  classe: string | null;
  niveau_id: number | null;
  niveau: string | null;
  sous_systeme_id: number | null;
  sous_systeme: string | null;
}

export interface CalendrierAnnuel {
  annee: { id: number; libelle: string; date_debut: string; date_fin: string };
  regles: RegleCalendrier[];
}

export async function fetchCalendrierScolaire(): Promise<CalendrierAnnuel> {
  const { data } = await http.get<ApiResponse<CalendrierAnnuel>>(
    "/calendrier-scolaire",
  );
  return data.data;
}

export async function enregistrerRegleCalendrier(payload: {
  date: string;
  est_ouvert: boolean;
  motif?: string | null;
  classe_id?: number | null;
  niveau_id?: number | null;
  sous_systeme_id?: number | null;
}): Promise<RegleCalendrier> {
  const { data } = await http.post<ApiResponse<RegleCalendrier>>(
    "/calendrier-scolaire",
    payload,
  );
  return data.data;
}

export async function supprimerRegleCalendrier(id: number): Promise<void> {
  await http.delete(`/calendrier-scolaire/${id}`);
}

/** Un créneau de cours de l'emploi du temps, pour un jour donné. */
export interface CoursDuJour {
  id: number;
  heure_debut: string;
  heure_fin: string;
  classe_id: number | null;
  classe: string | null;
  matiere: string | null;
  enseignant: string | null;
  salle: string | null;
}

/** Une leçon dont la date prévue tombe ce jour-là. */
export interface LeconDuJour {
  id: number;
  titre: string;
  classe_id: number | null;
  classe: string | null;
  matiere: string | null;
  enseignant: string | null;
  date_realisee: string | null;
}

export interface DetailJourCalendrier {
  date: string;
  jour: number;
  classes_fermees: string[];
  cours: CoursDuJour[];
  lecons: LeconDuJour[];
}

export async function fetchJourCalendrier(
  date: string,
  cible: { classe_id?: number | null; niveau_id?: number | null; sous_systeme_id?: number | null } = {},
): Promise<DetailJourCalendrier> {
  const { data } = await http.get<ApiResponse<DetailJourCalendrier>>(
    `/calendrier-scolaire/${date}`,
    { params: cible },
  );
  return data.data;
}

export async function recalculerDatesPrevues(): Promise<{ modifiees: number }> {
  const { data } = await http.post<ApiResponse<{ modifiees: number }>>(
    "/calendrier-scolaire/recalculer",
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Import groupé de la classe (une feuille par matière)                */
/* ------------------------------------------------------------------ */

/** Ce que l'import groupé a fait du classeur, feuille par feuille. */
export interface ResultatImportClasse {
  creees: number;
  completees: number;
  matieres_importees: number;
  feuilles_ignorees: string[];
}

export async function telechargerModeleProgressionClasse(
  classeId: number,
  nomClasse: string,
): Promise<void> {
  await telechargerFichier(
    `/classes/${classeId}/progression/modele`,
    undefined,
    `modele-progression-${nomClasse}.xlsx`,
  );
}

export async function importerProgressionClasse(
  classeId: number,
  fichier: File,
): Promise<ResultatImportClasse> {
  const corps = new FormData();
  corps.append("fichier", fichier);

  const { data } = await http.post<ApiResponse<ResultatImportClasse>>(
    `/classes/${classeId}/progression/import`,
    corps,
  );
  return data.data;
}

// ------------------------------------------- Copie entre classes (même matière)

export interface CibleCopieProgression {
  classe_matiere_id: number;
  classe: string;
  enseignant: string | null;
  a_deja_une_fiche: boolean;
}

export async function fetchCiblesCopieProgression(
  classeMatiereId: number,
): Promise<CibleCopieProgression[]> {
  const { data } = await http.get<ApiResponse<CibleCopieProgression[]>>(
    `/classe-matieres/${classeMatiereId}/progression/cibles-copie`,
  );
  return data.data;
}

export interface ResultatCopieProgression {
  copiees: string[];
  ignorees: string[];
}

export async function copierProgression(
  classeMatiereId: number,
  classeMatiereIdsCibles: number[],
): Promise<ResultatCopieProgression> {
  const { data } = await http.post<ApiResponse<ResultatCopieProgression>>(
    `/classe-matieres/${classeMatiereId}/progression/copier`,
    { classe_matiere_ids: classeMatiereIdsCibles },
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Ma journée                                                          */
/* ------------------------------------------------------------------ */

export type MotifAbsence = "maladie" | "inconnu" | "scolarite" | "permission";

export const MOTIFS: Record<MotifAbsence, string> = {
  maladie: "Maladie",
  inconnu: "Inconnu",
  scolarite: "Scolarité",
  permission: "Permission",
};

export interface AffectationJournee {
  classe_matiere_id: number;
  classe_id: number;
  classe: string;
  matiere: string;
  heure_debut: string;
  heure_fin: string;
}

export interface LigneAppel {
  eleve_id: number;
  nom_complet: string;
  matricule: string | null;
  statut: "present" | "absent" | "retard" | "renvoye";
  motif: MotifAbsence | null;
  pointe: boolean;
}

export interface ChampPersonnaliseDef {
  id: number;
  libelle: string;
  type: "texte" | "nombre" | "case";
}

export interface FeuilleJournee {
  seance: {
    id: number;
    date: string;
    heure_debut: string;
    heure_fin: string;
    statut: string;
    /** Leçon saisie à la main (matière sans programme ou leçon hors programme). */
    contenu: string | null;
    observations: string | null;
    donnees_personnalisees: Record<string, string | number | boolean>;
    /** Déclaration verrouillée (cf. `SeanceController`, `appelVerrouillePour`). */
    verrouille?: boolean;
    /**
     * Preuve exigée pour CETTE séance — `qr`, `code` ou `libre`. Résolue
     * serveur avec la classe de la séance, donc avec son sous-système : elle
     * peut différer de celle portée par le compte (`/me`), qui ignore la
     * classe et ne voit que la règle « toute l'école ».
     */
    methode_validation_seance?: 'qr' | 'code' | 'libre';
    /** D'où vient la méthode : `direction` (dispense de rôle), `agent`, `regle`, `defaut`. */
    validation_source?: 'direction' | 'agent' | 'regle' | 'defaut';
  };
  lecons: {
    id: number;
    titre: string;
    chemin: string;
    sequence: string | null;
    faite_aujourdhui: boolean;
    deja_traitee: boolean;
    /** Auteur de la validation sur cette séance (enseignant ou direction) — null si inconnu. */
    validee_par: string | null;
    /** Jour où la leçon a été validée ; null tant qu'elle ne l'est pas. */
    date_validation: string | null;
  }[];
  appel: LigneAppel[];
  champs_personnalises: ChampPersonnaliseDef[];
}

export async function fetchMesAffectations(
  date?: string,
): Promise<AffectationJournee[]> {
  const { data } = await http.get<ApiResponse<AffectationJournee[]>>(
    "/ma-journee",
    {
      params: date ? { date } : undefined,
    },
  );
  return data.data;
}

export async function fetchFeuilleJournee(
  classeMatiereId: number,
  date?: string,
): Promise<FeuilleJournee> {
  const { data } = await http.get<ApiResponse<FeuilleJournee>>(
    `/ma-journee/${classeMatiereId}`,
    {
      params: date ? { date } : undefined,
    },
  );
  return data.data;
}

export async function enregistrerJournee(
  classeMatiereId: number,
  payload: {
    date?: string;
    lecons: number[];
    actions_lecons?: {
      operation_id: string;
      action: 'creer';
      lecon_id: number;
      fiche: { titre: string; date_prevue: string };
    }[];
    contenu?: string | null;
    appel: { eleve_id: number; statut: string; motif: MotifAbsence | null }[];
    observations?: string | null;
    donnees_personnalisees?: Record<string, string | number | boolean>;
    qr_token?: string | null;
    /** Code court de la salle, saisi à la main — alternative au scan (cf. Classe::code_salle). */
    code_salle?: string | null;
  },
): Promise<FeuilleJournee> {
  const { data } = await http.post<ApiResponse<FeuilleJournee>>(
    `/ma-journee/${classeMatiereId}`,
    payload,
  );
  return data.data;
}

/** Heures prévues vs réalisées de l'enseignant connecté, pour le jour, la semaine, le mois et l'année en cours. */
export interface HeuresCouverturePeriode {
  heures_prevues: number;
  heures_realisees: number;
  taux: number;
  seances_prevues: number;
  seances_realisees: number;
  seances_annulees: number;
  seances_en_retard: number;
}

export type HeuresCouverturePeriodes = Record<
  "jour" | "semaine" | "mois" | "annee",
  HeuresCouverturePeriode
>;

export async function fetchHeuresCouverturePeriodes(): Promise<HeuresCouverturePeriodes> {
  const { data } = await http.get<ApiResponse<HeuresCouverturePeriodes>>(
    "/ma-journee/couverture-periodes",
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Journée de l'école (vue admin, tous les cours du jour)              */
/* ------------------------------------------------------------------ */

export type StatutCoursJour = "prevue" | "effectuee" | "annulee" | "en_retard";

/** Un cours du jour, tel que vu par l'administration — toute l'école, pas seulement ses propres affectations. */
export interface CoursJourAdmin {
  classe_matiere_id: number;
  classe_id: number | null;
  classe: string | null;
  matiere: string | null;
  enseignant: string | null;
  heure_debut: string;
  heure_fin: string;
  salle: string | null;
  seance_id: number | null;
  statut: StatutCoursJour;
  lecons_traitees: number;
  contenu: string | null;
  eleves_pointes: number;
  verrouille: boolean;
}

export async function fetchJourneeEcole(date?: string): Promise<CoursJourAdmin[]> {
  const { data } = await http.get<ApiResponse<CoursJourAdmin[]>>(
    "/ma-journee/ecole",
    { params: date ? { date } : undefined },
  );
  return data.data;
}

/** Résout le cours en cours dans une salle à partir de son QR code. */
export interface ResolutionQr {
  classe_matiere_id: number;
  classe_id: number;
  classe: string;
  matiere: string;
  qr_token: string;
}

export async function resoudreQr(token: string): Promise<ResolutionQr> {
  const { data } = await http.get<ApiResponse<ResolutionQr>>(
    `/ma-journee/qr/${token}`,
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Champs personnalisés (tableaux d'informations spécifiques)          */
/* ------------------------------------------------------------------ */

export async function fetchChampsPersonnalises(
  classeMatiereId: number,
): Promise<ChampPersonnaliseDef[]> {
  const { data } = await http.get<ApiResponse<ChampPersonnaliseDef[]>>(
    `/classe-matieres/${classeMatiereId}/champs-personnalises`,
  );
  return data.data;
}

export async function enregistrerChampsPersonnalises(
  classeMatiereId: number,
  champs: { id?: number; libelle: string; type: "texte" | "nombre" | "case" }[],
): Promise<ChampPersonnaliseDef[]> {
  const { data } = await http.put<ApiResponse<ChampPersonnaliseDef[]>>(
    `/classe-matieres/${classeMatiereId}/champs-personnalises`,
    { champs },
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Évaluations                                                         */
/* ------------------------------------------------------------------ */

export type TypeEvaluation = "interrogation" | "devoir" | "examen";

export interface EvaluationQuestion {
  id?: number;
  enonce: string;
  bareme_question: number;
}

export interface Evaluation {
  id: number;
  titre: string;
  type: TypeEvaluation;
  date_prevue: string | null;
  bareme: number;
  competences: string | null;
  progression_item_id: number | null;
  lecon: string | null;
  cree_par: string | null;
  bareme_questions: number;
  questions: EvaluationQuestion[];
}

export interface EvaluationPayload {
  titre: string;
  type: TypeEvaluation;
  date_prevue: string | null;
  bareme: number;
  competences: string | null;
  progression_item_id: number | null;
  questions: EvaluationQuestion[];
}

export async function fetchEvaluations(
  classeMatiereId: number,
): Promise<Evaluation[]> {
  const { data } = await http.get<ApiResponse<Evaluation[]>>(
    `/classe-matieres/${classeMatiereId}/evaluations`,
  );
  return data.data;
}

export async function creerEvaluation(
  classeMatiereId: number,
  payload: EvaluationPayload,
): Promise<Evaluation> {
  const { data } = await http.post<ApiResponse<Evaluation>>(
    `/classe-matieres/${classeMatiereId}/evaluations`,
    payload,
  );
  return data.data;
}

export async function modifierEvaluation(
  id: number,
  payload: EvaluationPayload,
): Promise<Evaluation> {
  const { data } = await http.put<ApiResponse<Evaluation>>(
    `/evaluations/${id}`,
    payload,
  );
  return data.data;
}

export async function supprimerEvaluation(id: number): Promise<void> {
  await http.delete(`/evaluations/${id}`);
}

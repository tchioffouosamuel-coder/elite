import { http } from "@/shared/lib/http";
import type { ApiResponse } from "@/shared/types/api";
import type {
  RubriqueScolarite,
  StatutPaiement,
  ModePaiement,
  Echeancier,
} from "@/features/finance/api";
import type { DocumentBibliothequeLecture } from "@/features/bibliotheque/api";

// -------------------------------------------------------------- Mes enfants

export interface EnfantResume {
  id: number;
  matricule: string | null;
  nom_complet: string;
  sexe: "M" | "F";
  photo_url: string | null;
  classe: { id: number; nom: string } | null;
  school: { id: number; name: string } | null;
}

export async function fetchMesEnfants(): Promise<EnfantResume[]> {
  const { data } =
    await http.get<ApiResponse<EnfantResume[]>>("/parent/enfants");
  return data.data;
}

/** Documents de la bibliothèque numérique visibles pour les écoles de mes enfants — lecture seule. */
export async function fetchMaBibliotheque(): Promise<
  DocumentBibliothequeLecture[]
> {
  const { data } = await http.get<ApiResponse<DocumentBibliothequeLecture[]>>(
    "/parent/bibliotheque",
  );
  return data.data;
}

export interface TuteurTelephonePayload {
  numero: string;
  is_principal?: boolean;
}

export interface TuteurEnfant {
  id: number;
  nom_complet: string;
  telephone: string | null;
  telephones: TuteurTelephonePayload[];
  email: string | null;
  profession: string | null;
  lieu_service: string | null;
  adresse: string | null;
  lien_parente: string | null;
  is_principal: boolean;
}

export interface EnfantDossier {
  id: number;
  matricule: string | null;
  nom_complet: string;
  sexe: "M" | "F";
  date_naissance: string | null;
  lieu_naissance: string | null;
  nationalite: string | null;
  adresse: string | null;
  photo_url: string | null;
  photo_tenue_url: string | null;
  /** L'école laisse-t-elle la famille déposer la photo ? Faux par défaut, et dès qu'une photo existe. */
  photo_modifiable: boolean;
  redoublant: boolean;
  statut: string;
  classe: { id: number; nom: string; sous_systeme: string | null } | null;
  school: { id: number; name: string; type: string } | null;
  acte_naissance: {
    numero: string | null;
    lieu_delivrance: string | null;
    officier_etat_civil: string | null;
  };
  sante: {
    groupe_sanguin: string | null;
    situation_sanitaire: string | null;
    aptitude: "apte" | "inapte";
    allergies: string | null;
  };
  tuteurs: TuteurEnfant[];
}

export async function fetchEnfant(eleveId: number): Promise<EnfantDossier> {
  const { data } = await http.get<ApiResponse<EnfantDossier>>(
    `/parent/enfants/${eleveId}`,
  );
  return data.data;
}

// ------------------------------------------------------------------ Finance

export interface FinanceEnfant {
  montant_scolarite: number;
  remise: number;
  report_dette: number;
  total_du: number;
  total_paye: number;
  reste_a_payer: number;
  dette_anterieure_restante: number;
  reste_scolarite_a_payer: number;
  statut_paiement: StatutPaiement;
  rubriques: RubriqueScolarite[];
  versements: {
    numero_recu: string;
    date_versement: string;
    montant: number;
    mode: ModePaiement;
  }[];
  /** Échéancier de la scolarité ; `actif` à faux si l'école n'a pas découpé son année. */
  echeancier: Echeancier;
  date_limite_paiement: string | null;
  date_exclusion_insolvables: string | null;
  moratoire: { date_expiration: string; motif: string | null } | null;
}

export async function fetchFinanceEnfant(
  eleveId: number,
): Promise<FinanceEnfant | null> {
  const { data } = await http.get<ApiResponse<FinanceEnfant | null>>(
    `/parent/enfants/${eleveId}/finance`,
  );
  return data.data;
}

// --------------------------------------------------------------- Pédagogie

export interface LeconSemaine {
  id: number;
  matiere: string;
  titre: string;
  date_prevue: string;
  traitee: boolean;
}

export interface SemaineLecons {
  debut: string;
  fin: string;
  lecons: LeconSemaine[];
}

export interface LeconsSemaine {
  precedente: SemaineLecons;
  en_cours: SemaineLecons;
  suivante: SemaineLecons;
}

/** `[]` quand l'enfant n'a pas (encore) de classe — cf. `ParentEspaceController::leconsSemaine`. */
export async function fetchLeconsSemaineEnfant(
  eleveId: number,
): Promise<LeconsSemaine | []> {
  const { data } = await http.get<ApiResponse<LeconsSemaine | []>>(
    `/parent/enfants/${eleveId}/lecons-semaine`,
  );
  return data.data;
}

export interface CreneauEmploiDuTemps {
  id: number;
  jour: number;
  heure_debut: string;
  heure_fin: string;
  salle: string | null;
  matiere: string | null;
  enseignant: string | null;
  classe: string | null;
  tronc_commun: boolean;
}

export async function fetchEmploiDuTempsEnfant(
  eleveId: number,
): Promise<CreneauEmploiDuTemps[]> {
  const { data } = await http.get<ApiResponse<CreneauEmploiDuTemps[]>>(
    `/parent/enfants/${eleveId}/emploi-du-temps`,
  );
  return data.data;
}

export const emploiDuTempsPdfEnfantUrl = (eleveId: number) =>
  `/parent/enfants/${eleveId}/emploi-du-temps/pdf`;

// ---------------------------------------------------------------- Assiduité

export interface AbsenceEnfant {
  date: string;
  statut: "absent" | "retard";
  motif: string | null;
  justifie: boolean;
  remarque: string | null;
}

export async function fetchAbsencesEnfant(
  eleveId: number,
): Promise<AbsenceEnfant[]> {
  const { data } = await http.get<ApiResponse<AbsenceEnfant[]>>(
    `/parent/enfants/${eleveId}/absences`,
  );
  return data.data;
}

export interface JourAssiduite {
  date: string;
  statut: "present" | "absent_justifiee" | "absent_non_justifiee";
}

/** Une entrée par journée où l'enfant a eu au moins un pointage, sur l'année scolaire active. */
export async function fetchAssiduiteEnfant(
  eleveId: number,
): Promise<JourAssiduite[]> {
  const { data } = await http.get<ApiResponse<JourAssiduite[]>>(
    `/parent/enfants/${eleveId}/assiduite`,
  );
  return data.data;
}

export type MotifJustification = "maladie" | "scolarite" | "permission";

export interface JustificationEnfant {
  id: number;
  date_debut: string;
  date_fin: string;
  motif: MotifJustification;
  description: string | null;
  statut: "en_attente" | "appliquee";
}

export async function fetchJustificationsEnfant(
  eleveId: number,
): Promise<JustificationEnfant[]> {
  const { data } = await http.get<ApiResponse<JustificationEnfant[]>>(
    `/parent/enfants/${eleveId}/justifications`,
  );
  return data.data;
}

export async function soumettreJustification(
  eleveId: number,
  payload: {
    date_debut: string;
    date_fin?: string;
    motif: MotifJustification;
    description?: string;
  },
): Promise<JustificationEnfant> {
  const { data } = await http.post<ApiResponse<JustificationEnfant>>(
    `/parent/enfants/${eleveId}/justifications`,
    payload,
  );
  return data.data;
}

// ------------------------------------------------------------- Observations

export interface ObservationEnfant {
  id: number;
  contenu: string;
  auteur: string | null;
  origine: "parent" | "ecole";
  date: string;
}

export async function fetchObservationsEnfant(
  eleveId: number,
): Promise<ObservationEnfant[]> {
  const { data } = await http.get<ApiResponse<ObservationEnfant[]>>(
    `/parent/enfants/${eleveId}/observations`,
  );
  return data.data;
}

export async function soumettreObservation(
  eleveId: number,
  contenu: string,
): Promise<ObservationEnfant> {
  const { data } = await http.post<ApiResponse<ObservationEnfant>>(
    `/parent/enfants/${eleveId}/observations`,
    { contenu },
  );
  return data.data;
}

// ----------------------------------------------------------------- Infirmerie

export interface VisiteInfirmerieEnfant {
  id: number;
  date_visite: string;
  raison: string | null;
  malaises: { id: number; label_fr: string; label_en: string }[];
  soins_prodiges: string | null;
  observations: string | null;
  enregistre_par: string | null;
}

export async function fetchVisitesInfirmerieEnfant(
  eleveId: number,
): Promise<VisiteInfirmerieEnfant[]> {
  const { data } = await http.get<ApiResponse<VisiteInfirmerieEnfant[]>>(
    `/parent/enfants/${eleveId}/visites-infirmerie`,
  );
  return data.data;
}

// ----------------------------------------------------------------- Discipline

export interface SanctionEnfant {
  id: number;
  type: string;
  duree_jours: number | null;
  date_debut: string | null;
  date_fin: string | null;
  motif: string;
  commentaire: string | null;
  date_sanction: string;
  statut: string;
  impacte_bulletin: boolean;
  enregistre_par: string | null;
}

export interface DossierDisciplinaireEnfant {
  total_sanctions: number;
  sanctions_en_cours: number;
  est_exclu: boolean;
  motif_exclusion: string | null;
  date_exclusion: string | null;
  sanctions: SanctionEnfant[];
}

export async function fetchSanctionsEnfant(
  eleveId: number,
): Promise<DossierDisciplinaireEnfant> {
  const { data } = await http.get<ApiResponse<DossierDisciplinaireEnfant>>(
    `/parent/enfants/${eleveId}/sanctions`,
  );
  return data.data;
}

// ------------------------------------------------------ Notes de séquence

export type TendanceNote = "progression" | "stagnation" | "baisse" | null;

export interface NoteSequenceValeur {
  sequence_id: number;
  libelle: string;
  valeur?: number | null;
  total?: number | null;
  appreciation?: { id: number; label_fr: string; emoji: string | null; couleur: string | null } | null;
}

/** Une matière (secondaire) ou une compétence (primaire/maternelle) — jamais de rang ni de moyenne de classe par matière. */
/** Volets d'évaluation du primaire ; le libellé est traduit côté client. */
export type CodeVolet = "oral" | "ecrit" | "savoir_etre" | "pratique";

/**
 * Détail d'un volet dans une compétence du primaire : son barème dans cette
 * classe, et sa note sur chaque séquence affichée. Présent uniquement pour
 * les compétences notées (`mode: "note"`) — la maternelle apprécie, elle ne
 * chiffre pas.
 */
export interface VoletNotesEnfant {
  code: CodeVolet;
  bareme: number | null;
  notes: { sequence_id: number; valeur: number | null }[];
}

export interface MatiereNotesEnfant {
  matiere_id?: number;
  competence_id?: number;
  matiere?: string;
  competence?: string;
  abreviation: string | null;
  coefficient?: number;
  mode?: "note" | "appreciation";
  bareme?: number | null;
  notes: NoteSequenceValeur[];
  /** Primaire seulement : oral/écrit/savoir-être/pratique derrière le total. */
  volets?: VoletNotesEnfant[];
  tendance: TendanceNote;
}

/**
 * Une séquence du trimestre affiché. `intermediaire` marque celles qu'aucun
 * bulletin ne sanctionne (la 1re du trimestre) : elles seules portent la
 * moyenne de l'enfant et son rang de classe, renseignés dès qu'une note de la
 * séquence existe. `rang` et `effectif_classe` restent `null` pour un élève
 * hors du classement (pas inscrit sur l'année active) : la moyenne s'affiche
 * alors seule.
 */
export interface SequenceNotesEnfant {
  id: number;
  libelle: string;
  intermediaire: boolean;
  moyenne: number | null;
  rang: number | null;
  effectif_classe: number | null;
}

/**
 * Jamais de moyenne NI DE RANG TRIMESTRIELS ici : réservés au bulletin
 * officiel publié (cf. ParentEspaceController::notes()) — seules les
 * séquences intermédiaires en portent, par séquence (`sequences[].moyenne` /
 * `.rang`).
 *
 * `bloque` : l'établissement masque les notes de séquence tant que l'arriéré
 * dépasse son seuil (réglage `seuil_blocage_notes`) — seuls `bloque` et
 * `reste_a_payer` sont alors renseignés, le reste de la forme est absent.
 */
export interface NotesSequenceEnfant {
  bloque?: true;
  reste_a_payer?: number;
  eleve?: { id: number; nom_complet: string };
  trimestre?: { id: number; libelle: string };
  sequences?: SequenceNotesEnfant[];
  matieres?: MatiereNotesEnfant[];
  competences?: MatiereNotesEnfant[];
  tendance_generale?: TendanceNote;
}

export async function fetchNotesSequenceEnfant(
  eleveId: number,
  trimestreId?: number,
): Promise<NotesSequenceEnfant> {
  const { data } = await http.get<ApiResponse<NotesSequenceEnfant>>(
    `/parent/enfants/${eleveId}/notes`,
    { params: trimestreId ? { trimestre_id: trimestreId } : undefined },
  );
  return data.data;
}

// --------------------------------------------------- Révision d'identité/santé

export interface ModificationEnfantPayload {
  nom_complet?: string;
  sexe?: "M" | "F";
  date_naissance?: string;
  lieu_naissance?: string;
  adresse?: string;
  numero_acte_naissance?: string;
  lieu_delivrance_acte?: string;
  officier_etat_civil?: string;
  groupe_sanguin?: string;
  situation_sanitaire?: string;
  aptitude?: "apte" | "inapte";
  allergies?: string;
}

export interface ModificationEnfantResume {
  id: number;
  donnees: ModificationEnfantPayload;
  statut: "en_attente" | "validee" | "rejetee";
  motif_rejet: string | null;
  created_at: string;
  traite_le: string | null;
}

export async function fetchModificationEnAttente(
  eleveId: number,
): Promise<ModificationEnfantResume | null> {
  const { data } = await http.get<ApiResponse<ModificationEnfantResume | null>>(
    `/parent/enfants/${eleveId}/modification`,
  );
  return data.data;
}

/** Historique complet — y compris les demandes déjà traitées, pour que le parent voie le retour donné à chacune. */
export async function fetchHistoriqueModifications(
  eleveId: number,
): Promise<ModificationEnfantResume[]> {
  const { data } = await http.get<ApiResponse<ModificationEnfantResume[]>>(
    `/parent/enfants/${eleveId}/modifications`,
  );
  return data.data;
}

export async function soumettreModification(
  eleveId: number,
  donnees: ModificationEnfantPayload,
  photo?: File,
): Promise<ModificationEnfantResume> {
  let payload: ModificationEnfantPayload | FormData = donnees;
  if (photo) {
    const form = new FormData();
    Object.entries(donnees).forEach(([key, value]) => {
      if (value !== undefined && value !== null) form.append(key, String(value));
    });
    form.append("photo", photo);
    payload = form;
  }
  const { data } = await http.post<ApiResponse<ModificationEnfantResume>>(
    `/parent/enfants/${eleveId}/modification`,
    payload,
  );
  return data.data;
}

// ------------------------------------------------------------ Préinscription

// ------------------------------------------------------- Informations manquantes

export interface EnfantChampsManquants {
  id: number;
  nom_complet: string;
  champs: string[];
}

export interface TuteurChampsManquants {
  id: number;
  champs: string[];
}

export interface ChampsManquants {
  tuteur: TuteurChampsManquants | null;
  enfants: EnfantChampsManquants[];
  total: number;
}

/** Vue d'ensemble des informations manquantes sur le compte connecté — déclenche l'alerte de complétion à l'ouverture du portail. */
export async function fetchChampsManquants(): Promise<ChampsManquants> {
  const { data } = await http.get<ApiResponse<ChampsManquants>>(
    "/parent/champs-manquants",
  );
  return data.data;
}

export interface CompleterEnfantPayload {
  sexe?: "M" | "F";
  date_naissance?: string;
  lieu_naissance?: string;
  adresse?: string;
  numero_acte_naissance?: string;
  lieu_delivrance_acte?: string;
  officier_etat_civil?: string;
  groupe_sanguin?: string;
  situation_sanitaire?: string;
  allergies?: string;
}

/** Complète directement les champs encore vides de l'enfant — sans validation admin, cf. `soumettreModification` pour corriger une valeur déjà renseignée. */
export async function completerEnfant(
  eleveId: number,
  payload: CompleterEnfantPayload,
): Promise<EnfantDossier> {
  const { data } = await http.post<ApiResponse<EnfantDossier>>(
    `/parent/enfants/${eleveId}/completer`,
    payload,
  );
  return data.data;
}

export async function completerPhotoEnfant(
  eleveId: number,
  file: File,
): Promise<{ photo_url: string }> {
  const formData = new FormData();
  formData.append("photo", file);
  const { data } = await http.post<ApiResponse<{ photo_url: string }>>(
    `/parent/enfants/${eleveId}/completer/photo`,
    formData,
    { headers: { "Content-Type": "multipart/form-data" } },
  );
  return data.data;
}

export interface CompleterTuteurPayload {
  telephone?: string;
  email?: string;
  profession?: string;
  lieu_service?: string;
  adresse?: string;
}

export interface TuteurComplete {
  id: number;
  telephone: string | null;
  email: string | null;
  profession: string | null;
  lieu_service: string | null;
  adresse: string | null;
}

/** Complète directement les champs encore vides de la fiche tuteur du compte connecté. */
export async function completerTuteur(
  payload: CompleterTuteurPayload,
): Promise<TuteurComplete> {
  const { data } = await http.post<ApiResponse<TuteurComplete>>(
    "/parent/tuteur/completer",
    payload,
  );
  return data.data;
}

export type TypePreinscription = "existant" | "nouveau";
export type StatutPreinscription = "en_attente" | "validee" | "rejetee";

export interface TuteurPayload {
  nom_complet: string;
  /** @deprecated legacy shape — kept for reading old requêtes déjà soumises ; utiliser `telephones`. */
  telephone?: string;
  telephones?: TuteurTelephonePayload[];
  email?: string;
  profession?: string;
  lieu_service?: string;
  adresse?: string;
  lien_parente?: string;
  is_principal?: boolean;
}

export interface EleveProposePayload {
  nom_complet: string;
  sexe: "M" | "F";
  date_naissance: string;
  lieu_naissance?: string;
  adresse?: string;
  classe_id?: number | null;
  numero_acte_naissance?: string;
  lieu_delivrance_acte?: string;
  officier_etat_civil?: string;
  groupe_sanguin?: string;
  situation_sanitaire?: string;
  aptitude?: "apte" | "inapte";
  allergies?: string;
}

export interface PreinscriptionPayload {
  type: TypePreinscription;
  eleve_id?: number;
  school_id?: number;
  donnees_eleve: EleveProposePayload;
  donnees_tuteurs: TuteurPayload[];
  note_admin?: string;
  montant_verser?: number;
  mode_versement?: ModePaiement;
  reference_externe?: string;
  rubriques_versement?: {
    affectation: RubriqueScolarite["cle"];
    dossier_frais_annexe_id?: number | null;
    libelle?: string;
    montant: number;
  }[];
}

export interface PreinscriptionResume {
  id: number;
  type: TypePreinscription;
  statut: StatutPreinscription;
  eleve: { id?: number; nom_complet: string } | null;
  nom_propose: string | null;
  /** École visée — fixée au dépôt, non modifiable ensuite. */
  school: { id: number; name: string } | null;
  montant_verser: number | null;
  motif_rejet: string | null;
  created_at: string;
  traite_le: string | null;
}

export async function fetchMesPreinscriptions(): Promise<
  PreinscriptionResume[]
> {
  const { data } = await http.get<ApiResponse<PreinscriptionResume[]>>(
    "/parent/preinscriptions",
  );
  return data.data;
}

export async function soumettrePreinscription(
  payload: PreinscriptionPayload,
): Promise<PreinscriptionResume> {
  const { data } = await http.post<ApiResponse<PreinscriptionResume>>(
    "/parent/preinscriptions",
    payload,
  );
  return data.data;
}

export interface PreinscriptionDetail extends PreinscriptionResume {
  donnees_eleve: EleveProposePayload;
  donnees_tuteurs: TuteurPayload[];
  note_admin: string | null;
  mode_versement: ModePaiement | null;
  reference_externe: string | null;
}

/** Détail d'une préinscription du compte connecté — pour préremplir son formulaire de modification tant qu'elle est en attente. */
export async function fetchMaPreinscription(
  id: number,
): Promise<PreinscriptionDetail> {
  const { data } = await http.get<ApiResponse<PreinscriptionDetail>>(
    `/parent/preinscriptions/${id}`,
  );
  return data.data;
}

/** Corrige une préinscription déjà déposée — le seul geste possible tant qu'elle est en attente : en redéposer une nouvelle est refusé côté API. */
export async function modifierPreinscription(
  id: number,
  payload: Omit<PreinscriptionPayload, "type" | "eleve_id" | "school_id">,
): Promise<PreinscriptionResume> {
  const { data } = await http.put<ApiResponse<PreinscriptionResume>>(
    `/parent/preinscriptions/${id}`,
    payload,
  );
  return data.data;
}

export interface EcoleDisponible {
  id: number;
  name: string;
  type: "maternelle" | "primaire" | "secondaire";
}

export async function fetchEcolesDisponibles(): Promise<EcoleDisponible[]> {
  const { data } = await http.get<ApiResponse<EcoleDisponible[]>>(
    "/parent/ecoles-disponibles",
  );
  return data.data;
}

export async function fetchClassesDisponibles(
  schoolId: number,
): Promise<{ id: number; nom: string }[]> {
  const { data } = await http.get<ApiResponse<{ id: number; nom: string }[]>>(
    `/parent/ecoles/${schoolId}/classes`,
  );
  return data.data;
}

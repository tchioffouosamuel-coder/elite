import { http } from "@/shared/lib/http";
import type { ApiResponse } from "@/shared/types/api";
import type { Departement } from "@/features/personnel/api";

/**
 * Compétence évaluée du primaire et de la maternelle : l'unité que le bulletin
 * note. Elle dit CE QUE l'on évalue ; les matières n'en sont que le contenu
 * enseigné, et le barème appartient à son attribution à une classe
 * ({@link ClasseCompetence}) — la même compétence ne se note pas de la même
 * façon au CP et au CM2.
 */
export interface Competence {
  id: number;
  label_fr: string;
  label_en: string | null;
  abbreviation: string | null;
  ordre: number;
  statut: string;
  matieres_count?: number;
  classes_count?: number;
  matieres?: {
    id: number;
    nom: string;
    nom_en: string | null;
    abbreviation: string | null;
  }[];
  school_id?: number;
  school?: {
    id: number;
    name: string;
    code: string;
    type: "maternelle" | "primaire" | "secondaire";
  } | null;
}

export interface CompetencePayload {
  label_fr: string;
  label_en?: string | null;
  abbreviation?: string | null;
  ordre?: number | null;
  statut?: string;
  school_id?: number | null;
}

/**
 * Barème d'une compétence DANS UNE CLASSE. Envoyé à l'attribution (il
 * s'applique alors à tout le lot) comme à sa modification.
 */
export interface BaremeCompetencePayload {
  /** Barème dans cette classe : la moyenne générale ramène le total obtenu sur 20. Sans objet en maternelle, qui évalue par appréciation. */
  notation?: number | null;
  evalue_pratique?: boolean;
  /** Points par volet ; un volet laissé vide compte pour 0. Sans objet en maternelle. */
  repartition_volets?: Record<string, number> | null;
}

export interface Matiere {
  id: number;
  nom: string;
  nom_en: string | null;
  abbreviation: string | null;
  statut: string;
  /** Renseignée au primaire et en maternelle ; nulle au secondaire. */
  competence_id: number | null;
  competence?: {
    id: number;
    label_fr: string;
    label_en: string | null;
  } | null;
  /** Absent des réponses de création/modification, qui ne comptent pas les classes. */
  classes_count?: number;
  departement: Departement | null;
  school_id?: number;
  school?: {
    id: number;
    name: string;
    code: string;
    type: "maternelle" | "primaire" | "secondaire";
  } | null;
}

export interface ClasseEnseignantMatiere {
  classe_matiere_id: number;
  classe: { id: number; nom: string } | null;
  enseignant: { id: number; nom_complet: string } | null;
  coefficient: number;
}

export interface TroncCommunGroupe {
  id: number;
  nom: string;
  matiere_id: number;
  matiere: string | null;
  personnel_id: number;
  enseignant: string | null;
  classes: { id: number; nom: string }[];
}

export interface MatierePayload {
  nom: string;
  nom_en?: string | null;
  abbreviation?: string | null;
  departement_id?: number | null;
  school_id?: number | null;
  /** Compétence dont la matière est un contenu — primaire et maternelle. */
  competence_id?: number | null;
}

/**
 * Compétence attribuée à une classe : c'est ici que vit le barème, puisqu'il
 * varie d'une classe à l'autre.
 */
export interface ClasseCompetence {
  classe_competence_id: number;
  classe_id: number;
  competence_id: number;
  competence: Competence | null;
  /**
   * Enseignant nommé sur la compétence ; nul tant que le titulaire la tient.
   * C'est la valeur du formulaire, pas celle de la colonne.
   */
  personnel_id: number | null;
  /**
   * Qui tient réellement la compétence — le responsable nommé, à défaut le
   * titulaire de la classe, et `herite` dit lequel des deux.
   */
  enseignant: { id: number; nom_complet: string; herite: boolean } | null;
  /** Barème dans cette classe. Nul en maternelle, qui évalue par appréciation. */
  notation: number | null;
  evalue_pratique: boolean;
  /** Volets évalués dans cette classe, dans l'ordre d'affichage du bulletin. */
  volets: string[];
  /** Points par volet ; à parts égales à défaut de réglage explicite. */
  repartition_volets: Record<string, number>;
  groupe: number;
  statut: string;
}

export interface ClasseMatiere {
  id: number;
  matiere: {
    id: number;
    nom: string;
    nom_en: string | null;
    abbreviation: string | null;
  };
  enseignant: { id: number; nom_complet: string } | null;
  coefficient: number;
  quota_horaire: number | null;
  groupe: number;
  competences: string | null;
  /**
   * Présent quand cette matière, avec cet enseignant, est enseignée en tronc
   * commun : un seul cours pour plusieurs classes d'un même niveau. Les
   * classes listées incluent celle qu'on regarde.
   */
  tronc_commun?: { id: number; nom: string; classes: { id: number; nom: string }[] } | null;
  statut: string;
}

export interface ClasseMatierePayload {
  matiere_id: number;
  personnel_id?: number | null;
  coefficient: number;
  quota_horaire?: number | null;
  groupe?: number;
  /** Compétences évaluées imprimées sur le bulletin, séparées par « | ». */
  competences?: string | null;
}

export interface Sequence {
  id: number;
  ordre: number;
  libelle: string;
  /** Le personnel peut-il encore saisir des notes sur cette séquence ? */
  saisie_ouverte: boolean;
  /** Les familles voient-elles les notes de cette séquence en ligne ? */
  notes_publiees: boolean;
  /** … et la moyenne/le rang qui vont avec ? Réglable à part. */
  classement_publie: boolean;
}

export interface Trimestre {
  id: number;
  annee_scolaire_id: number;
  libelle: string;
  ordre: number;
  date_debut: string | null;
  date_fin: string | null;
  is_active: boolean;
  annee_active?: boolean;
  sequences: Sequence[];
}

export async function fetchMatieres(): Promise<Matiere[]> {
  const { data } = await http.get<ApiResponse<Matiere[]>>("/matieres");
  return data.data;
}

/** Classes où cette matière est enseignée, pour la modale « Enseignée dans X classe(s) ». */
export async function fetchMatiereClasses(
  id: number,
): Promise<ClasseEnseignantMatiere[]> {
  const { data } = await http.get<ApiResponse<ClasseEnseignantMatiere[]>>(
    `/matieres/${id}/classes`,
  );
  return data.data;
}

export async function fetchTroncCommunGroupes(): Promise<TroncCommunGroupe[]> {
  const { data } = await http.get<ApiResponse<TroncCommunGroupe[]>>(
    "/tronc-commun-groupes",
  );
  return data.data;
}

export async function creerTroncCommunGroupe(payload: {
  matiere_id: number;
  personnel_id: number;
  nom: string;
  classe_ids: number[];
}): Promise<TroncCommunGroupe> {
  const { data } = await http.post<ApiResponse<TroncCommunGroupe>>(
    "/tronc-commun-groupes",
    payload,
  );
  return data.data;
}

export async function createMatiere(payload: MatierePayload): Promise<Matiere> {
  const { data } = await http.post<ApiResponse<Matiere>>("/matieres", payload);
  return data.data;
}

export async function updateMatiere(
  id: number,
  payload: MatierePayload,
): Promise<Matiere> {
  const { data } = await http.put<ApiResponse<Matiere>>(
    `/matieres/${id}`,
    payload,
  );
  return data.data;
}

export async function deleteMatiere(id: number): Promise<void> {
  await http.delete(`/matieres/${id}`);
}

export async function batchDeleteMatieres(ids: number[]): Promise<void> {
  await http.post("/matieres/batch-delete", { ids });
}

/** Rattache (ou détache, avec `competenceId` à `null`) une même compétence à plusieurs matières en un appel. */
export async function batchCompetenceMatieres(
  ids: number[],
  competenceId: number | null,
): Promise<{ modifiees: number; installees: number }> {
  const { data } = await http.post<
    ApiResponse<{ modifiees: number; installees: number }>
  >("/matieres/batch-competence", { ids, competence_id: competenceId });
  return data.data;
}

/**
 * Fusionne deux matières en doublon : les affectations de classe de
 * `supprimeeId` rejoignent celles de `conserveeId` (notes, progression,
 * séances comprises), puis la matière en trop disparaît.
 */
export async function fusionnerMatieres(
  conserveeId: number,
  supprimeeId: number,
): Promise<{
  classes_deplacees: number;
  classes_fusionnees: number;
  notes_ignorees: number;
}> {
  const { data } = await http.post<
    ApiResponse<{
      classes_deplacees: number;
      classes_fusionnees: number;
      notes_ignorees: number;
    }>
  >("/matieres/fusionner", {
    conservee_id: conserveeId,
    supprimee_id: supprimeeId,
  });
  return data.data;
}

export async function fetchClasseMatieres(
  classeId: number,
): Promise<ClasseMatiere[]> {
  const { data } = await http.get<ApiResponse<ClasseMatiere[]>>(
    `/classes/${classeId}/matieres`,
  );
  return data.data;
}

export async function affecterMatiere(
  classeId: number,
  payload: ClasseMatierePayload,
): Promise<ClasseMatiere> {
  const { data } = await http.post<ApiResponse<ClasseMatiere>>(
    `/classes/${classeId}/matieres`,
    payload,
  );
  return data.data;
}

export interface ClasseMatiereUpdatePayload {
  personnel_id?: number | null;
  coefficient?: number;
  quota_horaire?: number | null;
  /** Compétences évaluées imprimées sur le bulletin, séparées par « | ». */
  competences?: string | null;
  /** Reporte les compétences sur les autres classes du tronc commun. */
  propager_tronc_commun?: boolean;
}

export async function modifierAffectation(
  classeMatiereId: number,
  payload: ClasseMatiereUpdatePayload,
): Promise<ClasseMatiere> {
  const { data } = await http.put<ApiResponse<ClasseMatiere>>(
    `/classe-matieres/${classeMatiereId}`,
    payload,
  );
  return data.data;
}

export async function retirerMatiere(classeMatiereId: number): Promise<void> {
  await http.delete(`/classe-matieres/${classeMatiereId}`);
}

export async function copierAffectations(payload: {
  affectation_ids: number[];
  classe_ids: number[];
}): Promise<{ copiees: number; ignorees: number }> {
  const { data } = await http.post<
    ApiResponse<{ copiees: number; ignorees: number }>
  >("/classe-matieres/copier", payload);
  return data.data;
}

async function chargerTrimestres(classeId?: number): Promise<Trimestre[]> {
  const { data } = await http.get<ApiResponse<Trimestre[]>>("/trimestres", {
    params: classeId ? { classe_id: classeId } : undefined,
  });
  return data.data;
}

export async function fetchTrimestres(): Promise<Trimestre[]> {
  return chargerTrimestres();
}

export async function fetchTrimestresPourClasse(classeId: number): Promise<Trimestre[]> {
  return chargerTrimestres(classeId);
}

export async function modifierSaisieSequence(id: number, saisieOuverte: boolean): Promise<Sequence> {
  const { data } = await http.patch<ApiResponse<Sequence>>(`/sequences/${id}/saisie`, {
    saisie_ouverte: saisieOuverte,
  });
  return data.data;
}

/**
 * Ce que les familles voient de la séquence. Les deux drapeaux se règlent
 * séparément : on n'envoie que celui qui change.
 */
export async function modifierPublicationSequence(
  id: number,
  champs: { notes_publiees?: boolean; classement_publie?: boolean },
): Promise<Sequence> {
  const { data } = await http.patch<ApiResponse<Sequence>>(`/sequences/${id}/publication`, champs);
  return data.data;
}

export interface MonAffectation {
  classe_matiere_id: number;
  classe_id: number;
  classe: string;
  matiere: string;
  /** % d'élèves notés sur la séquence active ; `null` hors séquence active. */
  taux_remplissage: number | null;
}

/**
 * Classes et matières où l'utilisateur connecté enseigne, toute l'année —
 * contrairement à `fetchMesAffectations` de « Ma journée », qui ne garde que
 * les créneaux prévus le jour même.
 */
export async function fetchMesAffectationsActives(): Promise<MonAffectation[]> {
  const { data } = await http.get<ApiResponse<MonAffectation[]>>(
    "/classe-matieres/mes-affectations",
  );
  return data.data;
}

/* ------------------------------------------------------------------ */
/* Compétences évaluées — primaire et maternelle                       */
/* ------------------------------------------------------------------ */

export async function fetchCompetences(): Promise<Competence[]> {
  const { data } = await http.get<ApiResponse<Competence[]>>("/competences");
  return data.data;
}

export async function creerCompetence(
  payload: CompetencePayload,
): Promise<Competence> {
  const { data } = await http.post<ApiResponse<Competence>>(
    "/competences",
    payload,
  );
  return data.data;
}

export async function modifierCompetence(
  id: number,
  payload: CompetencePayload,
): Promise<Competence> {
  const { data } = await http.put<ApiResponse<Competence>>(
    `/competences/${id}`,
    payload,
  );
  return data.data;
}

/**
 * Supprime une compétence. Si des notes existent déjà, l'API répond 409 tant
 * que `motDePasse` n'est pas fourni — voir `CompetenceController::destroy()`
 * côté API pour la logique complète.
 */
export async function supprimerCompetence(
  id: number,
  motDePasse?: string,
): Promise<void> {
  await http.delete(
    `/competences/${id}`,
    motDePasse ? { data: { mot_de_passe: motDePasse } } : undefined,
  );
}

/**
 * Supprime plusieurs compétences d'un coup. Si l'une d'elles porte déjà des
 * notes, l'API répond 409 tant que `motDePasse` n'est pas fourni — même
 * logique que `supprimerCompetence`.
 */
export async function batchDeleteCompetences(
  ids: number[],
  motDePasse?: string,
): Promise<{ supprimees: number }> {
  const { data } = await http.post<ApiResponse<{ supprimees: number }>>(
    "/competences/batch-delete",
    { ids, mot_de_passe: motDePasse },
  );
  return data.data;
}

/** Compétences attribuées à une classe. */
export async function fetchCompetencesClasse(
  classeId: number,
): Promise<ClasseCompetence[]> {
  const { data } = await http.get<ApiResponse<ClasseCompetence[]>>(
    `/classes/${classeId}/competences`,
  );
  return data.data;
}

/**
 * Attribue des compétences à une classe. Les matières de chaque compétence y
 * sont installées d'office — c'est tout l'objet du bloc.
 *
 * `bareme` vaut pour toutes les compétences du lot et pour cette classe seule.
 * Omis, il laisse intact le barème d'une attribution déjà en place.
 */
export async function attribuerCompetences(
  classeId: number,
  competenceIds: number[],
  bareme?: BaremeCompetencePayload,
): Promise<{ attribuees: number; matieres: number }> {
  const { data } = await http.post<
    ApiResponse<{ attribuees: number; matieres: number }>
  >(`/classes/${classeId}/competences`, {
    competence_ids: competenceIds,
    ...bareme,
  });
  return data.data;
}

/**
 * Règle le barème, le groupe ou le statut d'une compétence dans une classe.
 *
 * `personnel_id` confie la compétence à un enseignant dans cette classe ;
 * `null` la rend au titulaire. L'API propage le choix aux matières que la
 * compétence a installées. Omettre la clé laisse la délégation en place.
 */
export async function modifierAttributionCompetence(
  classeCompetenceId: number,
  payload: BaremeCompetencePayload & {
    groupe?: number
    statut?: string
    personnel_id?: number | null
  },
): Promise<ClasseCompetence> {
  const { data } = await http.put<ApiResponse<ClasseCompetence>>(
    `/classe-competences/${classeCompetenceId}`,
    payload,
  );
  return data.data;
}

/**
 * Retire une compétence d'une classe. Si des notes existent déjà, l'API
 * répond 409 tant que `motDePasse` n'est pas fourni — voir
 * `CompetenceController::retirer()` côté API pour la logique complète.
 */
export async function retirerCompetenceClasse(
  classeCompetenceId: number,
  motDePasse?: string,
): Promise<void> {
  await http.delete(
    `/classe-competences/${classeCompetenceId}`,
    motDePasse ? { data: { mot_de_passe: motDePasse } } : undefined,
  );
}

/**
 * Recopie des attributions de compétences vers d'autres classes. Le barème
 * suit ; l'enseignant non — c'est le titulaire de la classe d'arrivée qui
 * reprend les compétences qu'elle reçoit. Une compétence déjà attribuée dans
 * la classe visée est ignorée, jamais écrasée.
 */
export async function copierCompetencesClasse(payload: {
  attribution_ids: number[];
  classe_ids: number[];
}): Promise<{ copiees: number; ignorees: number; matieres: number }> {
  const { data } = await http.post<
    ApiResponse<{ copiees: number; ignorees: number; matieres: number }>
  >("/classe-competences/copier", payload);
  return data.data;
}

/**
 * Retire plusieurs compétences d'une classe. Dès qu'une seule du lot porte
 * des notes, l'API répond 409 tant que `motDePasse` n'est pas fourni — même
 * règle que la suppression unitaire, appliquée au lot entier.
 */
export async function batchRetirerCompetencesClasse(
  ids: number[],
  motDePasse?: string,
): Promise<{ retirees: number }> {
  const { data } = await http.post<ApiResponse<{ retirees: number }>>(
    "/classe-competences/batch-delete",
    motDePasse ? { ids, mot_de_passe: motDePasse } : { ids },
  );
  return data.data;
}

/**
 * Change l'enseignant de plusieurs affectations d'un coup. Une matière
 * transversale couvre toutes les classes d'un niveau : reprendre son
 * professeur ligne par ligne est le geste que ceci supprime.
 *
 * `personnelId` nul détache l'enseignant — le seul moyen de corriger une
 * affectation posée sur le mauvais agent.
 */
export async function batchEnseignantAffectations(
  ids: number[],
  personnelId: number | null,
): Promise<{ modifiees: number; ignorees: number }> {
  const { data } = await http.post<
    ApiResponse<{ modifiees: number; ignorees: number }>
  >("/classe-matieres/batch-enseignant", { ids, personnel_id: personnelId });
  return data.data;
}

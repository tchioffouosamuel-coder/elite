import { http } from "@/shared/lib/http";
import type { ApiResponse, Pagination } from "@/shared/types/api";

export interface TuteurTelephone {
  id?: number;
  numero: string;
  is_principal: boolean;
}

export interface Tuteur {
  id: number;
  nom_complet: string;
  telephone: string | null;
  telephones: TuteurTelephone[];
  email: string | null;
  profession: string | null;
  adresse: string | null;
  lien_parente: string | null;
  is_principal: boolean;
}

export function telephonesTuteur(
  tuteur: Pick<Tuteur, "telephone" | "telephones">,
): string[] {
  return [
    ...new Set(
      [
        ...(tuteur.telephones ?? []).map((telephone) => telephone.numero),
        tuteur.telephone,
      ]
        .map((numero) => numero?.trim())
        .filter((numero): numero is string => Boolean(numero)),
    ),
  ];
}

/** Résultat de la recherche par similarité de nom, pour l'autocomplétion à l'inscription. */
export interface TuteurSuggestion {
  id: number;
  nom_complet: string;
  telephone: string | null;
  telephones: TuteurTelephone[];
  email: string | null;
  profession: string | null;
  adresse: string | null;
}

export interface Eleve {
  id: number;
  matricule: string | null;
  matricule_national: string | null;
  nom_complet: string;
  numero_ordre: number | null;
  sexe: "M" | "F";
  date_naissance: string | null;
  age: number | null;
  lieu_naissance: string | null;
  numero_acte_naissance: string | null;
  ecole_precedente: string | null;
  lieu_ecole_precedente: string | null;
  moyenne_entree: number | null;
  rang_entree: string | null;
  adresse: string | null;
  nationalite: string | null;
  refugie: "Oui" | "Non" | null;
  deplace_interne: "Oui" | "Non" | null;
  bororo: "Oui" | "Non" | null;
  baka: "Oui" | "Non" | null;
  photo_url: string | null;
  groupe_sanguin: string | null;
  situation_sanitaire: string | null;
  aptitude: "apte" | "inapte" | null;
  allergies: string | null;
  redoublant: boolean;
  statut: "actif" | "parti" | "exclu";
  non_reinscrit_annee_active: boolean;
  preinscription_active?: boolean;
  total_versements?: number;
  /** Payé sur l'année active (absent si non calculé par l'endpoint appelé). */
  montant_paye?: number;
  /** Reste à payer sur l'année active (absent si non calculé par l'endpoint appelé). */
  dette?: number;
  school_id: number | null;
  school: {
    id: number;
    name: string;
    code: string;
    type: "maternelle" | "primaire" | "secondaire";
  } | null;
  classe: { id: number; nom: string; niveau: string | null } | null;
  tuteurs: Tuteur[];
}

export interface EleveTuteurInput {
  /** Renseigné uniquement quand une suggestion de l'autocomplétion a été choisie — sinon, saisie considérée comme un nouveau tuteur. */
  tuteur_id?: number;
  nom_complet: string;
  telephones: { numero: string; is_principal: boolean }[];
  profession?: string;
  lien_parente?: string;
  is_principal?: boolean;
}

export interface ElevePayload {
  classe_id?: number | null;
  nom_complet: string;
  matricule_national?: string | null;
  sexe: "M" | "F";
  date_naissance?: string | null;
  lieu_naissance?: string | null;
  numero_acte_naissance?: string | null;
  ecole_precedente?: string | null;
  lieu_ecole_precedente?: string | null;
  moyenne_entree?: number | null;
  rang_entree?: string | null;
  adresse?: string | null;
  refugie?: "Oui" | "Non" | null;
  deplace_interne?: "Oui" | "Non" | null;
  bororo?: "Oui" | "Non" | null;
  baka?: "Oui" | "Non" | null;
  statut?: Eleve["statut"];
  tuteurs?: EleveTuteurInput[];
}

export async function fetchEleves(params: {
  search?: string;
  classe_id?: number;
  page?: number;
  per_page?: number;
  /**
   * Par défaut, seuls les élèves inscrits pour l'année active (préinscription
   * validée) sont renvoyés (cf. `Eleve::scopeInscritAnneeActive()` côté API).
   * Passer `tous: true` pour les écrans qui doivent voir tout le monde —
   * infirmerie, page des dettes antérieures, outils de correction de données
   * (doublons, élèves sans classe).
   */
  tous?: boolean;
}): Promise<{
  items: Eleve[];
  pagination: Pagination;
}> {
  const { data } = await http.get<ApiResponse<Eleve[]>>("/eleves", { params });
  return { items: data.data, pagination: data.meta!.pagination! };
}

/**
 * Recherche transverse : nom de l'élève, matricule, ou nom/téléphone d'un de
 * ses tuteurs. Résultats non paginés, bornés côté API — pensée pour une
 * recherche rapide (ex. un appel entrant dont on n'a que le numéro), pas
 * pour remplacer la liste filtrée de `fetchEleves`.
 *
 * Jamais restreinte aux inscrits de l'année active : elle doit aussi
 * retrouver un ancien élève pas encore réinscrit.
 */
export async function rechercheGlobaleEleves(q: string): Promise<Eleve[]> {
  const { data } = await http.get<ApiResponse<Eleve[]>>(
    "/eleves/recherche-globale",
    { params: { q } },
  );
  return data.data;
}

/**
 * Autocomplétion utilisée à l'inscription : propose les tuteurs déjà connus
 * de l'école dont le nom ressemble à la saisie en cours, pour éviter de
 * ressaisir un parent qui a déjà un autre enfant inscrit.
 */
export async function rechercheTuteurs(q: string): Promise<TuteurSuggestion[]> {
  const { data } = await http.get<ApiResponse<TuteurSuggestion[]>>(
    "/tuteurs/recherche",
    { params: { q } },
  );
  return data.data;
}

export interface MatriculeNationalResult {
  etablissement: string | null;
  fullname: string | null;
  classe: string | null;
  date_naissance: string | null;
  sexe: string | null;
  matricule_national: string | null;
}

export async function rechercherMatriculeNational(
  studentName: string,
): Promise<MatriculeNationalResult[]> {
  const { data } = await http.get<ApiResponse<MatriculeNationalResult[]>>(
    "/matricule-national/recherche",
    { params: { student_name: studentName.trim() } },
  );
  return data.data;
}

/** Champs acceptés par l'autocomplétion de valeurs suggérées (cf. `fetchValeursSuggerees`). */
export type ChampValeurSuggeree =
  | "eleves.lieu_naissance"
  | "eleves.adresse"
  | "tuteurs.adresse"
  | "tuteurs.profession";

/**
 * Valeurs déjà saisies pour un champ donné, pour l'autocomplétion "douce" (la
 * saisie reste libre) des champs texte répétitifs du formulaire d'inscription.
 * Sans `q` : valeurs les plus fréquentes/récentes (plafonnées à 15 côté API).
 * Avec `q` : recherche par sous-chaîne, insensible à la casse et aux accents.
 */
export async function fetchValeursSuggerees(
  champ: ChampValeurSuggeree,
  q?: string,
): Promise<string[]> {
  const { data } = await http.get<ApiResponse<{ valeurs: string[] }>>(
    "/valeurs-suggerees",
    { params: { champ, q: q || undefined } },
  );
  return data.data.valeurs;
}

export async function fetchEleve(id: number): Promise<Eleve> {
  const { data } = await http.get<ApiResponse<Eleve>>(`/eleves/${id}`);
  return data.data;
}

export interface ParcoursAnnee {
  annee_scolaire: { id: number; libelle: string };
  classe_nom: string;
  niveau_libelle: string | null;
  moyenne_annuelle: number | null;
  rang_annuel: number | null;
  decision: "admis" | "redouble" | "exclu" | "diplome";
  gracie: boolean;
  motif: string | null;
}

/** Parcours scolaire de l'élève, une ligne par année — alimenté à chaque conseil de classe validé. */
export async function fetchParcoursEleve(id: number): Promise<ParcoursAnnee[]> {
  const { data } = await http.get<ApiResponse<ParcoursAnnee[]>>(
    `/eleves/${id}/parcours`,
  );
  return data.data;
}

export async function createEleve(payload: ElevePayload): Promise<Eleve> {
  const { data } = await http.post<ApiResponse<Eleve>>("/eleves", payload);
  return data.data;
}

export async function updateEleve(
  id: number,
  payload: ElevePayload,
): Promise<Eleve> {
  const { data } = await http.put<ApiResponse<Eleve>>(`/eleves/${id}`, payload);
  return data.data;
}

export async function archiveEleve(id: number): Promise<void> {
  await http.put(`/eleves/${id}`, { statut: "parti" });
}

export async function reactivateEleve(id: number): Promise<void> {
  await http.put(`/eleves/${id}`, { statut: "actif" });
}

export async function uploadElevePhoto(id: number, file: File): Promise<Eleve> {
  const formData = new FormData();
  formData.append("photo", file);
  const { data } = await http.post<ApiResponse<Eleve>>(
    `/eleves/${id}/photo`,
    formData,
    {
      headers: { "Content-Type": "multipart/form-data" },
    },
  );
  return data.data;
}

export async function deleteElevePhoto(id: number): Promise<Eleve> {
  const { data } = await http.delete<ApiResponse<Eleve>>(`/eleves/${id}/photo`);
  return data.data;
}

/** Point 19 de la punch-list Elites-tech : l'enseignant corrige le numéro de liste sans porter eleves.update. */
export async function definirNumeroOrdreEleve(id: number, numeroOrdre: number): Promise<Eleve> {
  const { data } = await http.patch<ApiResponse<Eleve>>(`/eleves/${id}/numero-ordre`, { numero_ordre: numeroOrdre });
  return data.data;
}

export async function deleteEleve(id: number): Promise<void> {
  await http.delete(`/eleves/${id}`);
}

export async function batchDeleteEleves(
  ids: number[],
): Promise<{ deleted: number }> {
  const { data } = await http.post<ApiResponse<{ deleted: number }>>(
    "/eleves/batch-delete",
    { ids },
  );
  return data.data;
}

export async function traitementAutomatiqueDoublons(): Promise<{
  fusionnes: number;
  conflits: {
    nom: string;
    conservee_id: number;
    autre_id: number;
    raison: string;
  }[];
  ambigus: { nom: string; ids: number[] }[];
}> {
  const { data } = await http.post<
    ApiResponse<{
      fusionnes: number;
      conflits: {
        nom: string;
        conservee_id: number;
        autre_id: number;
        raison: string;
      }[];
      ambigus: { nom: string; ids: number[] }[];
    }>
  >("/eleves/doublons/traitement-automatique");
  return data.data;
}

export interface MembreDoublon {
  id: number;
  matricule: string | null;
  statut: string;
  classe: string | null;
  date_naissance: string | null;
  total_versements: number;
  created_at: string | null;
  tuteur: { nom_complet: string; telephone: string | null } | null;
}

export interface GroupeDoublonDetaille {
  nom: string;
  /** null pour un groupe « potentiel » : les fiches n'ont justement pas la même date de naissance — voir `membres[].date_naissance` individuellement. */
  date_naissance: string | null;
  ecole: string | null;
  /** true = même nom + même école mais date de naissance manquante ou différente sur au moins une fiche — à vérifier à la main, jamais fusionné automatiquement. */
  potentiel: boolean;
  /** 3 = plusieurs exemplaires déjà payés (le plus sensible), 2 = plusieurs actifs dans une classe, 1 = le reste. */
  urgence: 1 | 2 | 3;
  membres: MembreDoublon[];
}

export async function fetchDoublonsDetailles(): Promise<{
  certains: GroupeDoublonDetaille[];
  potentiels: GroupeDoublonDetaille[];
}> {
  const { data } = await http.get<
    ApiResponse<{
      certains: GroupeDoublonDetaille[];
      potentiels: GroupeDoublonDetaille[];
    }>
  >("/eleves/doublons");
  return data.data;
}

export async function fusionnerDoublon(
  conserveeId: number,
  autreId: number,
): Promise<{ fusionne: boolean; raison?: string }> {
  const { data } = await http.post<
    ApiResponse<{ fusionne: boolean; raison?: string }>
  >("/eleves/doublons/fusionner", {
    conservee_id: conserveeId,
    autre_id: autreId,
  });
  return data.data;
}

/**
 * Fiches sans classe, jamais préinscrites et sans la moindre trace
 * d'activité (cf. `Eleve::scopeNonPreinscritSansHistorique` côté API) — les
 * doublons laissés par un import massif mal dédupliqué, jamais un élève
 * ayant réellement fréquenté l'école.
 */
export async function fetchNonPreinscritsSansHistorique(): Promise<Eleve[]> {
  const { data } = await http.get<ApiResponse<Eleve[]>>(
    "/eleves/non-preinscrits-sans-historique",
  );
  return data.data;
}

/** Supprime le lot prévisualisé par `fetchNonPreinscritsSansHistorique` — recalculé côté serveur au moment de la suppression, jamais les ids reçus tels quels. */
export async function supprimerNonPreinscritsSansHistorique(): Promise<{
  deleted: number;
}> {
  const { data } = await http.delete<ApiResponse<{ deleted: number }>>(
    "/eleves/non-preinscrits-sans-historique",
  );
  return data.data;
}

/** Pour comprendre un aperçu vide : par quelle table chaque fiche sans classe est-elle retenue. */
export async function fetchDiagnosticNonPreinscritsSansHistorique(): Promise<{
  sans_classe: number;
  candidats: number;
  blocages: Record<string, number>;
}> {
  const { data } = await http.get<
    ApiResponse<{
      sans_classe: number;
      candidats: number;
      blocages: Record<string, number>;
    }>
  >("/eleves/non-preinscrits-sans-historique/diagnostic");
  return data.data;
}

export async function normaliserMatricules(): Promise<{ normalises: number }> {
  const { data } = await http.post<ApiResponse<{ normalises: number }>>(
    "/eleves/normaliser-matricules",
  );
  return data.data;
}

/** Change la classe d'un élève au sein de la même école. */
export async function changerClasseEleve(
  id: number,
  classeId: number,
): Promise<Eleve> {
  return updateEleve(id, { classe_id: classeId } as ElevePayload);
}

/** Transfère un élève vers une classe d'une autre école du complexe (super admin uniquement). */
export async function transfererEleveEcole(
  id: number,
  schoolId: number,
  classeId: number,
): Promise<Eleve> {
  const { data } = await http.post<ApiResponse<Eleve>>(
    `/eleves/${id}/transfert`,
    {
      school_id: schoolId,
      classe_id: classeId,
    },
  );
  return data.data;
}

export async function batchChangerClasseEleves(
  ids: number[],
  classeId: number,
): Promise<{ transferes: number }> {
  const { data } = await http.post<ApiResponse<{ transferes: number }>>(
    "/eleves/batch-transfert-classe",
    { ids, classe_id: classeId },
  );
  return data.data;
}

// ---------------------------------------------------------------- Rapports

/** Une colonne = un critère compté indépendamment (pas une répartition croisée). */
export interface LigneEffectifs {
  nouveaux: number;
  redoublants: number;
  camerounais: number;
  refugies: number;
  effectif: number;
}

export interface RecapitulatifEcole {
  school: { id: number; name: string };
  classe?: { id: number; nom: string } | null;
  garcons: LigneEffectifs;
  filles: LigneEffectifs;
  total: LigneEffectifs;
}

export interface RecapitulatifSousSysteme {
  school: { id: number; name: string };
  sous_systemes: {
    sous_systeme: { id: number; nom: string } | null;
    garcons: LigneEffectifs;
    filles: LigneEffectifs;
    total: LigneEffectifs;
  }[];
}

/** `age` : notation exacte années.mois (ex. "1.2" = 1 an 2 mois), pas l'âge arrondi à l'année révolue. */
export interface LigneAge {
  age: string;
  annees: number;
  mois: number;
  garcons: number;
  filles: number;
  total: number;
  /** Liste nominative des élèves de cet âge, dépliée à la demande. */
  eleves: {
    id: number;
    matricule: string | null;
    nom_complet: string;
    sexe: "M" | "F";
    classe: string | null;
    date_naissance: string | null;
  }[];
}

export async function fetchRecapitulatifEffectifs(
  classeId?: number | null,
): Promise<RecapitulatifEcole[]> {
  const { data } = await http.get<ApiResponse<RecapitulatifEcole[]>>(
    "/eleves/recapitulatif-effectifs",
    {
      params: classeId ? { classe_id: classeId } : undefined,
    },
  );
  return data.data;
}

export async function fetchRecapitulatifSousSystemes(): Promise<
  RecapitulatifSousSysteme[]
> {
  const { data } = await http.get<ApiResponse<RecapitulatifSousSysteme[]>>(
    "/eleves/recapitulatif-sous-systemes",
  );
  return data.data;
}

export async function fetchTableauAges(params: {
  school_id?: number | null;
  sous_systeme_id?: number | null;
  classe_id?: number | null;
}): Promise<LigneAge[]> {
  const { data } = await http.get<ApiResponse<LigneAge[]>>(
    "/eleves/tableau-ages",
    { params },
  );
  return data.data;
}

/** Ouvre (ou renvoie) l'accès au portail parent pour ce tuteur — identifiant : son numéro de téléphone. */
export async function creerCompteParent(tuteurId: number): Promise<{
  user_id: number;
  identifiant: string;
  mot_de_passe_provisoire: string | null;
}> {
  const { data } = await http.post<
    ApiResponse<{
      user_id: number;
      identifiant: string;
      mot_de_passe_provisoire: string | null;
    }>
  >(`/tuteurs/${tuteurId}/compte-parent`);
  return data.data;
}

/** Ouvre (ou renvoie) l'accès au portail élève pour cette fiche — identifiant : son matricule. */
export async function creerCompteEleve(eleveId: number): Promise<{
  user_id: number;
  identifiant: string;
  mot_de_passe_provisoire: string | null;
}> {
  const { data } = await http.post<
    ApiResponse<{
      user_id: number;
      identifiant: string;
      mot_de_passe_provisoire: string | null;
    }>
  >(`/eleves/${eleveId}/compte-eleve`);
  return data.data;
}

export async function basculerAccesEleve(eleveId: number): Promise<void> {
  await http.post(`/eleves/${eleveId}/basculer-acces`);
}

export async function supprimerCompteEleve(eleveId: number): Promise<void> {
  await http.delete(`/eleves/${eleveId}/compte-eleve`);
}

// ----------------------------------------------------------- Comptes parents

export interface TuteurCompte {
  id: number;
  nom_complet: string;
  telephone: string | null;
  email: string | null;
  profession: string | null;
  adresse: string | null;
  a_compte: boolean;
  acces_bloque: boolean;
  enfants: { id: number; nom_complet: string; voir_resultats: boolean }[];
}

export interface TuteurModification {
  nom_complet: string;
  profession: string | null;
  adresse: string | null;
  telephone: string | null;
  email: string | null;
}

/**
 * Modifie la fiche d'un tuteur. Renvoie le message du serveur : il signale le
 * cas où le numéro a changé sans que l'identifiant de connexion du parent
 * puisse suivre (compte partagé, ou numéro déjà pris).
 */
export async function modifierTuteur(
  id: number,
  payload: TuteurModification,
): Promise<string> {
  const { data } = await http.put<ApiResponse<unknown>>(
    `/tuteurs/${id}`,
    payload,
  );
  return data.message;
}

export async function fetchTuteurs(params: {
  search?: string;
  sans_compte?: boolean;
  page?: number;
  per_page?: number;
}): Promise<{ items: TuteurCompte[]; pagination: Pagination }> {
  const { data } = await http.get<ApiResponse<TuteurCompte[]>>("/tuteurs", {
    params,
  });
  return { items: data.data, pagination: data.meta!.pagination! };
}

export async function reinitialiserMotDePasseParent(
  tuteurId: number,
): Promise<void> {
  await http.post(`/tuteurs/${tuteurId}/reinitialiser-mot-de-passe`);
}

/**
 * Retire le lien entre un parent et un enfant. L'API refuse (422) quand ce
 * parent est le seul tuteur de l'élève.
 */
export async function detacherEnfantParent(tuteurId: number, eleveId: number): Promise<void> {
  await http.delete(`/tuteurs/${tuteurId}/enfants/${eleveId}`);
}

/** Active/désactive l'accès de ce parent aux résultats (notes et bulletins) d'un enfant précis, sans bloquer le reste du compte. */
export async function basculerVisibiliteResultatsParent(
  tuteurId: number,
  eleveId: number,
): Promise<boolean> {
  const { data } = await http.post<ApiResponse<{ voir_resultats: boolean }>>(
    `/tuteurs/${tuteurId}/enfants/${eleveId}/basculer-resultats`,
  );
  return data.data.voir_resultats;
}

export async function rattacherEnfantsParent(
  tuteurId: number,
  eleveIds: number[],
): Promise<{ total: number }> {
  const { data } = await http.post<ApiResponse<{ total: number }>>(
    `/tuteurs/${tuteurId}/enfants`,
    {
      eleve_ids: eleveIds,
    },
  );
  return data.data;
}

/** Ouvre l'accès de tous les tuteurs de l'école qui n'en ont pas encore, en un seul appel — réservé aux petits effectifs, cf. `fetchTuteursSansCompte`/`assurerComptesParentChunk`. */
export async function creerComptesParentLot(): Promise<{
  crees: number;
  ignores: { tuteur: string; motif: string }[];
}> {
  const { data } = await http.post<
    ApiResponse<{ crees: number; ignores: { tuteur: string; motif: string }[] }>
  >("/tuteurs/comptes-parent-lot");
  return data.data;
}

/**
 * Liste stable des tuteurs sans accès, à découper en petits lots avant
 * d'appeler `assurerComptesParentChunk` — un seul appel dépasserait le délai
 * d'exécution du serveur pour un gros effectif (`Hash::make` est
 * délibérément coûteux).
 */
export async function fetchTuteursSansCompte(): Promise<number[]> {
  const { data } = await http.post<ApiResponse<{ ids: number[] }>>(
    "/tuteurs/comptes-parent-lot/preparer",
  );
  return data.data.ids;
}

export async function assurerComptesParentChunk(
  ids: number[],
): Promise<{ crees: number; ignores: { tuteur: string; motif: string }[] }> {
  const { data } = await http.post<
    ApiResponse<{ crees: number; ignores: { tuteur: string; motif: string }[] }>
  >("/tuteurs/comptes-parent-lot/traiter", { ids });
  return data.data;
}

export async function basculerAccesParent(tuteurId: number): Promise<void> {
  await http.post(`/tuteurs/${tuteurId}/basculer-acces`);
}

export async function supprimerCompteParent(tuteurId: number): Promise<void> {
  await http.post(`/tuteurs/${tuteurId}/supprimer-compte-parent`);
}

/** Supprime la fiche du tuteur elle-même — pas seulement son accès au portail, cf. `supprimerCompteParent`. */
export async function supprimerTuteur(tuteurId: number): Promise<void> {
  await http.delete(`/tuteurs/${tuteurId}`);
}

export interface MembreDoublonTuteur {
  id: number;
  nom_complet: string;
  telephone: string | null;
  email: string | null;
  a_compte: boolean;
  enfants: { id: number; nom_complet: string }[];
  created_at: string | null;
}

export interface GroupeDoublonTuteur {
  /** Forme normalisée (E.164) du numéro partagé par ce groupe. */
  telephone: string;
  ecole: string | null;
  membres: MembreDoublonTuteur[];
}

/** Doublons de fiches Tuteur — même numéro normalisé, même école (cf. `TuteurController::doublons`). */
export async function fetchDoublonsTuteurs(): Promise<GroupeDoublonTuteur[]> {
  const { data } =
    await http.get<ApiResponse<GroupeDoublonTuteur[]>>("/tuteurs/doublons");
  return data.data;
}

export async function fusionnerDoublonTuteur(
  conserveeId: number,
  autreId: number,
): Promise<void> {
  await http.post("/tuteurs/doublons/fusionner", {
    conservee_id: conserveeId,
    autre_id: autreId,
  });
}

// ------------------------------------------------- Usage du portail parent

export interface PointSerie {
  date: string;
  total: number;
}

export interface VolumeDemandes {
  total: number;
  serie: PointSerie[];
}

export interface VolumeDemandesAvecStatut extends VolumeDemandes {
  repartition: { en_attente: number; validee: number; rejetee: number };
}

export interface ParentUsageStats {
  periode: { jours: number; debut: string; fin: string };
  comptes?: {
    parents: EtatComptes;
    personnel: EtatComptes;
  };
  adoption: {
    tuteurs_total: number;
    comptes_parent_total: number;
    taux_adoption: number;
    comptes_ouverts_serie: PointSerie[];
  };
  activite: {
    connexions_totales: number;
    parents_actifs_distincts: number;
    parents_actifs_7j: number;
    serie_quotidienne: PointSerie[];
  };
  volumes: {
    preinscriptions: VolumeDemandesAvecStatut;
    modifications: VolumeDemandesAvecStatut;
    justifications: VolumeDemandes;
    observations: VolumeDemandes;
  };
  efficience: {
    delai_moyen_preinscriptions_heures: number | null;
    delai_moyen_modifications_heures: number | null;
  };
}

export interface EtatComptes {
  total: number;
  ouverts_dans_periode: number;
  actifs: number;
  dormants: number;
  jamais_connectes: number;
  desactives: number;
  taux_actifs: number;
  taux_dormants: number;
}

export async function fetchParentUsageStats(
  jours: 7 | 30 | 90,
): Promise<ParentUsageStats> {
  const { data } = await http.get<ApiResponse<ParentUsageStats>>(
    "/parent-usage-stats",
    { params: { jours } },
  );
  return data.data;
}

export type SegmentComptes = "parents" | "personnel";

export type CategorieComptes =
  | "total"
  | "ouverts_dans_periode"
  | "actifs"
  | "dormants"
  | "jamais_connectes"
  | "desactives";

export interface CompteIndividu {
  id: number;
  nom: string;
  email: string | null;
  telephone: string | null;
  actif: boolean;
  cree_le: string | null;
  derniere_connexion: string | null;
}

/** Détail nominatif derrière une carte « Comptes parents »/« Comptes du personnel » cliquée. */
export async function fetchComptesListe(
  segment: SegmentComptes,
  categorie: CategorieComptes,
  jours: 7 | 30 | 90,
): Promise<CompteIndividu[]> {
  const { data } = await http.get<ApiResponse<CompteIndividu[]>>(
    "/parent-usage-stats/comptes",
    { params: { segment, categorie, jours } },
  );
  return data.data;
}

export async function batchTransfererEleveEcole(
  ids: number[],
  schoolId: number,
  classeId: number,
): Promise<{ transferes: number }> {
  const { data } = await http.post<ApiResponse<{ transferes: number }>>(
    "/eleves/batch-transfert-ecole",
    { ids, school_id: schoolId, classe_id: classeId },
  );
  return data.data;
}

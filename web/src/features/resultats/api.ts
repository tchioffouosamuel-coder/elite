import { http } from "@/shared/lib/http";
import { telechargerFichier } from "@/shared/lib/download";
import { estSecondaire, type TypeEcole } from "@/shared/lib/ecole";
import type { ApiResponse } from "@/shared/types/api";

export interface Remplissage {
  trimestre: { id: number; libelle: string };
  unites: {
    id: number;
    libelle: string;
    bareme?: number;
    volets?: string[];
    enseignant: string | null;
    taux: number;
  }[];
}

interface RemplissageSecondaireBrut {
  trimestre: { id: number; libelle: string };
  matieres: {
    classe_matiere_id: number;
    matiere: string;
    bareme?: number;
    volets?: string[];
    enseignant: string | null;
    taux: number;
  }[];
}

export interface Classement {
  trimestre: { id: number; libelle: string };
  eleves: {
    eleve_id: number;
    nom_complet: string;
    moyenne: number | null;
    rang: number | null;
    cote: string;
    mention: string | null;
  }[];
}

export interface SuiviSaisiesLigne {
  classe_id: number
  classe: string
  matiere_id: number
  matiere: string
  enseignant_id: number | null
  enseignant: string | null
  notes_attendues: number
  notes_saisies: number
  /** Reste à saisir sur la séquence active, compté côté serveur. */
  notes_manquantes: number
  notes_taux: number
  lecons_attendues: number
  lecons_faites: number
  lecons_taux: number
}

export interface SuiviSaisies {
  sequence: { id: number; libelle: string; trimestre: string } | null
  lignes: SuiviSaisiesLigne[]
}

/**
 * Point 15 de la punch-list : tableau de bord admin/HM/principal — notes
 * manquantes et progression en retard, pour la séquence active de l'école.
 * Réservé à la permission `pedagogie.suivi_saisies` (jamais un enseignant).
 */
export async function fetchSuiviSaisies(classeId?: number, matiereId?: number): Promise<SuiviSaisies> {
  const { data } = await http.get<ApiResponse<SuiviSaisies>>('/suivi-saisies', {
    params: { classe_id: classeId, matiere_id: matiereId },
  })
  return data.data
}

export interface Palmares {
  trimestre: { id: number; libelle: string };
  /** Le palmarès couvre plusieurs établissements du complexe : l'école distingue alors les lignes. */
  multi_ecoles: boolean;
  eleves: {
    eleve_id: number;
    nom_complet: string;
    classe: string | null;
    /** Renseignée seulement quand le palmarès couvre plusieurs établissements. */
    ecole: string | null;
    moyenne: number;
    heures_non_justifiees: number;
  }[];
}

/**
 * Le primaire et la maternelle ont leur propre moteur de notation : les écrans
 * de résultats sont communs, seul l'endpoint interrogé change selon l'école
 * active. Les deux variantes renvoient la même enveloppe.
 */
function endpoint(classeId: number, ressource: string, ecoleType?: TypeEcole | null): string {
  return estSecondaire(ecoleType)
    ? `/classes/${classeId}/${ressource}`
    : `/classes/${classeId}/${ressource}-primaire`;
}

/** Réponse brute du primaire : l'unité suivie y est la compétence. */
interface RemplissagePrimaireBrut {
  trimestre: { id: number; libelle: string };
  competences: {
    classe_competence_id: number;
    competence: string;
    bareme?: number;
    volets?: string[];
    enseignant: string | null;
    taux: number;
  }[];
}

export async function fetchRemplissage(
  classeId: number,
  trimestreId?: number,
  ecoleType?: TypeEcole | null,
): Promise<Remplissage> {
  const { data } = await http.get<ApiResponse<RemplissageSecondaireBrut | RemplissagePrimaireBrut>>(
    endpoint(classeId, "remplissage", ecoleType),
    {
      params: trimestreId ? { trimestre_id: trimestreId } : undefined,
    },
  );

  const brut = data.data;

  // Les écrans sont communs aux cycles, mais l'unité évaluée diffère.
  if ("competences" in brut) {
    return {
      trimestre: brut.trimestre,
      unites: brut.competences.map((ligne) => ({
        id: ligne.classe_competence_id,
        libelle: ligne.competence,
        bareme: ligne.bareme,
        volets: ligne.volets,
        enseignant: ligne.enseignant,
        taux: ligne.taux,
      })),
    };
  }

  return {
    trimestre: brut.trimestre,
    unites: brut.matieres.map((ligne) => ({
      id: ligne.classe_matiere_id,
      libelle: ligne.matiere,
      bareme: ligne.bareme,
      volets: ligne.volets,
      enseignant: ligne.enseignant,
      taux: ligne.taux,
    })),
  };
}

export async function fetchClassement(
  classeId: number,
  trimestreId?: number,
  ecoleType?: TypeEcole | null,
): Promise<Classement> {
  const { data } = await http.get<ApiResponse<Classement>>(
    endpoint(classeId, "classement", ecoleType),
    {
      params: trimestreId ? { trimestre_id: trimestreId } : undefined,
    },
  );
  return data.data;
}

export async function fetchPalmares(
  trimestreId?: number,
  classeId?: number,
  sousSystemeId?: number,
): Promise<Palmares> {
  const { data } = await http.get<ApiResponse<Palmares>>("/palmares", {
    params: { trimestre_id: trimestreId, classe_id: classeId, sous_systeme_id: sousSystemeId },
  });
  return data.data;
}

/**
 * L'API exige un Bearer token dans l'en-tête, impossible via un simple lien
 * <a href>. On ouvre un onglet vide tout de suite (dans le geste utilisateur,
 * pour éviter le blocage de pop-up), puis on y charge le PDF récupéré en
 * blob une fois la requête authentifiée terminée.
 */
export async function ouvrirBulletin(
  eleveId: number,
  trimestreId?: number,
  ecoleType?: TypeEcole | null,
): Promise<void> {
  const url = estSecondaire(ecoleType)
    ? `/eleves/${eleveId}/bulletin`
    : `/eleves/${eleveId}/bulletin-primaire`;

  return ouvrirPdf(url, trimestreId);
}

/** Tous les bulletins de la classe dans un document unique, un élève par page. */
export async function ouvrirBulletinsClasse(
  classeId: number,
  trimestreId?: number,
  ecoleType?: TypeEcole | null,
): Promise<void> {
  return ouvrirPdf(endpoint(classeId, "bulletins", ecoleType), trimestreId);
}

/**
 * Synthèse trimestrielle d'une classe : le tableau d'ensemble du conseil de
 * classe (toute la classe en lignes, les matières en colonnes). Le PDF
 * s'ouvre dans un onglet comme un bulletin ; le classeur se télécharge et se
 * réimporte pour corriger les notes.
 */
export async function ouvrirSyntheseTrimestrielle(
  classeId: number,
  trimestreId?: number,
): Promise<void> {
  return ouvrirPdf(`/classes/${classeId}/synthese-trimestrielle/pdf`, trimestreId);
}

export async function telechargerSyntheseTrimestrielle(
  classeId: number,
  trimestreId?: number,
): Promise<void> {
  return telechargerFichier(
    `/classes/${classeId}/synthese-trimestrielle/export`,
    trimestreId ? { trimestre_id: trimestreId } : undefined,
    "synthese-trimestrielle.xlsx",
  );
}

export interface VerificationBulletin {
  eleve: { nom_complet: string; matricule: string | null };
  classe: string;
  ecole: string;
  trimestre: string;
  annee_scolaire: string | null;
  moyenne_generale: number | null;
  rang: number | null;
  effectif: number;
  cote: string;
  appreciation: string;
}

/** Page publique de vérification (QR code du bulletin) : aucune authentification requise. */
export async function fetchVerificationBulletin(
  eleveId: number,
  trimestreId: number,
  signature: string,
): Promise<VerificationBulletin> {
  const { data } = await http.get<ApiResponse<VerificationBulletin>>(
    `/verification-bulletin/${eleveId}/${trimestreId}/${signature}`,
  );
  return data.data;
}

// ------------------------------------- Import/export par enseignant (point 17)

export interface AffectationMatiere {
  classe_matiere_id: number;
  classe_id: number;
  classe: string;
  matiere: string;
  taux_remplissage: number | null;
  /** Notes restant à saisir sur la séquence active ; `null` s'il n'y en a pas. */
  notes_manquantes: number | null;
  notes_attendues: number | null;
  notes_saisies: number | null;
}

export interface AffectationCompetence {
  classe_competence_id: number;
  classe_id: number;
  classe: string;
  competence: string;
  taux_remplissage: number | null;
  /** Idem {@link AffectationMatiere}, volets de la compétence compris. */
  notes_manquantes: number | null;
  notes_attendues: number | null;
  notes_saisies: number | null;
}

/** Affectations secondaire (classe↔matière) d'un agent précis, choisi par la direction. */
export async function fetchAffectationsMatieresDe(personnelId: number): Promise<AffectationMatiere[]> {
  const { data } = await http.get<ApiResponse<AffectationMatiere[]>>(`/personnels/${personnelId}/classe-matieres`);
  return data.data;
}

/** Affectations primaire/maternelle (classe↔compétence) d'un agent précis, choisi par la direction. */
export async function fetchAffectationsCompetencesDe(personnelId: number): Promise<AffectationCompetence[]> {
  const { data } = await http.get<ApiResponse<AffectationCompetence[]>>(`/personnels/${personnelId}/classe-competences`);
  return data.data;
}

async function ouvrirPdf(url: string, trimestreId?: number): Promise<void> {
  const fenetre = window.open("", "_blank");

  const response = await http.get(url, {
    params: trimestreId ? { trimestre_id: trimestreId } : undefined,
    responseType: "blob",
  });

  const blobUrl = URL.createObjectURL(response.data as Blob);

  if (fenetre) {
    fenetre.location.href = blobUrl;
  } else {
    window.open(blobUrl, "_blank");
  }
}

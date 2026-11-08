import { http } from '@/shared/lib/http'
import type { ApiResponse } from '@/shared/types/api'
import type { EcheanceAvance, LigneEcheancier, PlafondAvance, StatutAvance, StatutBudget, StatutDemandeAvance } from '@/features/finance/api'
import type { DocumentBibliothequeLecture } from '@/features/bibliotheque/api'

/** Documents de la bibliothèque numérique visibles pour mon école — lecture seule. */
export async function fetchMaBibliotheque(): Promise<DocumentBibliothequeLecture[]> {
  const { data } = await http.get<ApiResponse<DocumentBibliothequeLecture[]>>('/mon-espace/bibliotheque')
  return data.data
}

// ---------------------------------------------------------------- Ma paie

export interface MonBulletinPaie {
  id: number
  numero: string | null
  periode_libelle: string
  annee: number
  mois: number
  salaire_brut: number
  total_deductions: number
  net_a_payer: number
  statut: 'valide' | 'paye'
  date_paiement: string | null
}

/** Mes bulletins de paie arrêtés (validés/payés) — jamais un brouillon, dont les montants peuvent encore changer. */
export async function fetchMesBulletinsPaie(): Promise<MonBulletinPaie[]> {
  const { data } = await http.get<ApiResponse<MonBulletinPaie[]>>('/mon-espace/paie')
  return data.data
}

export interface MonAvance {
  id: number
  montant: number
  nombre_mois: number | null
  mensualite: number | null
  mois_debut_remboursement: string | null
  date_avance: string
  motif: string | null
  montant_rembourse: number
  solde: number
  statut: StatutAvance
  echeances: EcheanceAvance[]
}

export interface MaDemandeAvance {
  id: number
  montant: number
  nombre_mois: number
  mensualite: number
  mois_debut_remboursement: string | null
  motif: string | null
  statut: StatutDemandeAvance
  motif_rejet: string | null
  created_at: string
  echeances: EcheanceAvance[]
}

export interface MonEspaceAvances {
  /** Salaire brut en cours et mensualité maximale : la borne du calendrier de remboursement. */
  plafond: PlafondAvance
  avances: MonAvance[]
  demandes: MaDemandeAvance[]
}

export async function fetchMesAvances(): Promise<MonEspaceAvances> {
  const { data } = await http.get<ApiResponse<MonEspaceAvances>>('/mon-espace/avances')
  return data.data
}

export async function soumettreDemandeAvance(payload: {
  montant: number
  echeancier: LigneEcheancier[]
  motif?: string | null
}): Promise<MaDemandeAvance> {
  const { data } = await http.post<ApiResponse<MaDemandeAvance>>('/mon-espace/avances/demandes', payload)
  return data.data
}

// ---------------------------------------------------------------- Budgets

export interface MonBudget {
  id: number
  libelle: string
  montant_alloue: number
  montant_depense: number
  solde: number
  statut: StatutBudget
  date_allocation: string
  note_gestion: string | null
}

export async function fetchMesBudgets(): Promise<{ budgets: MonBudget[] }> {
  const { data } = await http.get<ApiResponse<{ budgets: MonBudget[] }>>('/mon-espace/budgets')
  return data.data
}

export async function modifierNoteGestionMonBudget(id: number, note_gestion: string): Promise<{ note_gestion: string }> {
  const { data } = await http.put<ApiResponse<{ note_gestion: string }>>(`/mon-espace/budgets/${id}/note-gestion`, {
    note_gestion,
  })
  return data.data
}

// ---------------------------------------------------------- Articles d'inventaire

export type StatutDemandeArticle = 'en_attente' | 'validee' | 'rejetee'

export type CategorieArticleDemande = 'mobilier' | 'informatique' | 'pedagogique' | 'sport' | 'medical' | 'autre'

export interface DonneesArticleDemande {
  nom: string
  categorie: CategorieArticleDemande
  quantite: number
  etat?: 'bon' | 'moyen' | 'mauvais' | 'hors_service' | null
  localisation?: string | null
  notes?: string | null
}

export interface MaDemandeArticle {
  id: number
  donnees: DonneesArticleDemande
  photo_url: string | null
  statut: StatutDemandeArticle
  motif_rejet: string | null
  inventaire_article_id: number | null
  created_at: string
  traite_le: string | null
}

export async function fetchMesDemandesArticles(): Promise<MaDemandeArticle[]> {
  const { data } = await http.get<ApiResponse<MaDemandeArticle[]>>('/mon-espace/inventaire/demandes')
  return data.data
}

/** `photo` est facultative : une photo du matériel/besoin signalé, à l'appui de la demande. */
export async function soumettreDemandeArticle(payload: DonneesArticleDemande, photo?: File | null): Promise<MaDemandeArticle> {
  const formData = new FormData()
  Object.entries(payload).forEach(([cle, valeur]) => {
    if (valeur !== null && valeur !== undefined) formData.append(cle, String(valeur))
  })
  if (photo) formData.append('photo', photo)

  const { data } = await http.post<ApiResponse<MaDemandeArticle>>('/mon-espace/inventaire/demandes', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return data.data
}

import { http } from '@/shared/lib/http'
import type { ApiResponse, Pagination } from '@/shared/types/api'

/** Destinataires possibles d'un document — absent/vide = tout le monde. */
export type CibleBibliotheque = 'personnel' | 'parents'

export interface DocumentBibliotheque {
  id: number
  titre: string
  description: string | null
  fichier_url: string
  fichier_nom_original: string
  taille: number
  type_mime: string | null
  ecoles: { id: number; name: string }[]
  /** Classes auxquelles ce document est restreint — vide = toute l'école. */
  classes: { id: number; nom: string }[]
  cibles: CibleBibliotheque[] | null
  uploade_par: string | null
  created_at: string
}

/** Vue en lecture seule (espaces personnel/parent) : ni la liste des écoles, ni le déposant. */
export type DocumentBibliothequeLecture = Omit<DocumentBibliotheque, 'ecoles' | 'uploade_par'>

export async function fetchBibliotheque(params?: {
  search?: string
  page?: number
  per_page?: number
}): Promise<{ documents: DocumentBibliotheque[]; pagination: Pagination }> {
  const { data } = await http.get<ApiResponse<DocumentBibliotheque[]>>('/bibliotheque', { params })
  return { documents: data.data, pagination: data.meta!.pagination! }
}

/** `FormData` et non JSON : le document porte un fichier. */
export async function uploaderDocument(champs: {
  titre: string
  description?: string
  fichier: File
  school_ids: number[]
  classe_ids?: number[]
  cibles?: CibleBibliotheque[]
}): Promise<DocumentBibliotheque> {
  const formulaire = new FormData()
  formulaire.append('titre', champs.titre)
  if (champs.description) formulaire.append('description', champs.description)
  formulaire.append('fichier', champs.fichier)
  champs.school_ids.forEach((id) => formulaire.append('school_ids[]', String(id)))
  champs.classe_ids?.forEach((id) => formulaire.append('classe_ids[]', String(id)))
  champs.cibles?.forEach((c) => formulaire.append('cibles[]', c))

  const { data } = await http.post<ApiResponse<DocumentBibliotheque>>('/bibliotheque', formulaire, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return data.data
}

/** Import massif : un document par fichier, même ciblage et même description pour tous — le titre de chacun se déduit de son nom de fichier. */
export async function importerDocuments(champs: {
  fichiers: File[]
  description?: string
  school_ids: number[]
  classe_ids?: number[]
  cibles?: CibleBibliotheque[]
}): Promise<DocumentBibliotheque[]> {
  const formulaire = new FormData()
  champs.fichiers.forEach((fichier) => formulaire.append('fichiers[]', fichier))
  if (champs.description) formulaire.append('description', champs.description)
  champs.school_ids.forEach((id) => formulaire.append('school_ids[]', String(id)))
  champs.classe_ids?.forEach((id) => formulaire.append('classe_ids[]', String(id)))
  champs.cibles?.forEach((c) => formulaire.append('cibles[]', c))

  const { data } = await http.post<ApiResponse<DocumentBibliotheque[]>>('/bibliotheque/import', formulaire, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return data.data
}

/**
 * Modification d'un document déjà déposé : titre, description et ciblage
 * (écoles, classes, destinataires) — pas de remplacement de fichier.
 */
export async function modifierDocument(
  id: number,
  champs: {
    titre?: string
    description?: string | null
    school_ids?: number[]
    classe_ids?: number[]
    cibles?: CibleBibliotheque[] | null
  },
): Promise<DocumentBibliotheque> {
  const { data } = await http.put<ApiResponse<DocumentBibliotheque>>(`/bibliotheque/${id}`, champs)
  return data.data
}

/**
 * Remplace le fichier d'un document sans toucher à son titre ni à son
 * ciblage. Route séparée de la modification : PHP ne lit pas de corps
 * multipart sur un PUT, d'où ce POST dédié.
 */
export async function remplacerFichierDocument(id: number, fichier: File): Promise<DocumentBibliotheque> {
  const formulaire = new FormData()
  formulaire.append('fichier', fichier)

  const { data } = await http.post<ApiResponse<DocumentBibliotheque>>(`/bibliotheque/${id}/fichier`, formulaire, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return data.data
}

export async function supprimerDocument(id: number): Promise<void> {
  await http.delete(`/bibliotheque/${id}`)
}

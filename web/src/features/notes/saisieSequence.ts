import { estPersonnelDirection } from '@/shared/lib/direction'
import type { AuthUser } from '@/shared/store/authStore'

export function peutSaisirSequence(
  user: AuthUser | null,
  sequence: { saisie_ouverte?: boolean },
  trimestreActif: boolean,
): boolean {
  if (!user) return false
  const direction = estPersonnelDirection(user)
  return (direction || trimestreActif) &&
    ((!user.est_enseignant && direction) || sequence.saisie_ouverte === true)
}

/**
 * Colonnes du classeur de notes : une par séquence du trimestre, comme au
 * primaire (cf. `NoteService::colonne()` côté API). L'enseignant tenait
 * jusqu'ici un fichier par séquence, alors que les retouches de la première
 * arrivent encore pendant la seconde.
 */
export function colonnesImport(nbSequences: number): string[] {
  return ['Matricule', 'Nom complet', ...Array.from({ length: Math.max(nbSequences, 1) }, (_, i) => `Note S${i + 1}`)]
}

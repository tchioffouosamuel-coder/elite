import { useTranslation } from 'react-i18next'
import { CheckCircle2, PencilLine } from 'lucide-react'

/**
 * Ce qu'il reste à saisir sur une affectation, en clair — le pendant web de
 * la pastille de l'écran « Mes notes » du mobile.
 *
 * Le taux dit où en est la saisie, ce chiffre dit quoi faire : « 12 à
 * saisir » se relance tel quel auprès d'un enseignant, « 65 % » se calcule
 * d'abord. `null` (pas de séquence active, ou serveur muet) n'affiche rien
 * plutôt qu'un « à jour » qui ferait croire le travail terminé.
 */
export function ResteASaisirBadge({ manquantes }: { manquantes: number | null | undefined }) {
  const { t } = useTranslation()

  if (manquantes === null || manquantes === undefined) return <span className="text-navy-300">—</span>

  const complet = manquantes <= 0

  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset ${
        complet ? 'bg-green-50 text-green-700 ring-green-100' : 'bg-gold-50 text-gold-700 ring-gold-200'
      }`}
    >
      {complet ? <CheckCircle2 className="h-3.5 w-3.5" /> : <PencilLine className="h-3.5 w-3.5" />}
      {complet ? t('notes.a_jour') : t('notes.a_saisir', { count: manquantes })}
    </span>
  )
}

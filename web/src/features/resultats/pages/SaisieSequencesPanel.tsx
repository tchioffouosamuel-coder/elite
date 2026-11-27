import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Eye, EyeOff, LockKeyhole, LockKeyholeOpen, Medal, Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import {
  modifierPublicationSequence,
  modifierSaisieSequence,
  type Trimestre,
} from '@/features/pedagogie/api'
import { useAuthStore } from '@/shared/store/authStore'
import { erreur } from '@/shared/lib/alertes'
import type { ApiError } from '@/shared/types/api'

/**
 * Deux décisions distinctes par séquence, réunies ici parce que la direction
 * les prend au même moment, devant la même liste :
 *
 * - **la saisie** — le personnel peut-il encore entrer des notes ?
 * - **la publication** — les familles voient-elles ces notes en ligne, et le
 *   classement qui va avec ?
 *
 * Elles ne se déduisent pas l'une de l'autre : une séquence close à la
 * saisie reste normalement visible, et une séquence encore en cours de
 * remplissage se cache le temps qu'elle soit complète. D'où trois
 * interrupteurs et non un seul.
 *
 * Notes et classement sont eux-mêmes séparés : l'usage courant est de
 * montrer les notes et de retenir le rang jusqu'au conseil.
 */
export function SaisieSequencesPanel({ trimestres }: { trimestres: Trimestre[] }) {
  const { t } = useTranslation()
  const user = useAuthStore((s) => s.user)
  const can = useAuthStore((s) => s.can)
  const queryClient = useQueryClient()

  const rafraichir = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['trimestres'] }),
      queryClient.invalidateQueries({ queryKey: ['grille-primaire'] }),
    ])
  }

  const saisie = useMutation<unknown, ApiError, { id: number; ouverte: boolean }>({
    mutationFn: ({ id, ouverte }) => modifierSaisieSequence(id, ouverte),
    onSuccess: rafraichir,
    onError: (err) => erreur(err.message),
  })
  const publication = useMutation<
    unknown,
    ApiError,
    { id: number; champs: { notes_publiees?: boolean; classement_publie?: boolean } }
  >({
    mutationFn: ({ id, champs }) => modifierPublicationSequence(id, champs),
    onSuccess: rafraichir,
    onError: (err) => erreur(err.message),
  })
  const enCours = saisie.isPending || publication.isPending

  if (!user || user.est_enseignant || !can('trimestres.update')) return null

  const anneeId = trimestres.find((tr) => tr.annee_active)?.annee_scolaire_id
    ?? trimestres.find((tr) => tr.is_active)?.annee_scolaire_id
  const sequences = trimestres.filter((tr) => tr.annee_scolaire_id === anneeId)
    .sort((a, b) => a.ordre - b.ordre)
    .flatMap((tr) => [...tr.sequences].sort((a, b) => a.ordre - b.ordre)
      .map((sequence) => ({ ...sequence, trimestre: tr.libelle })))
  if (sequences.length === 0) return null

  return (
    <section className="border-y border-navy-100 py-3">
      <h2 className="mb-3 text-sm font-semibold text-navy-800">{t('notes.ouverture_saisie')}</h2>
      {/*
        Les séquences descendent en escalier, dans l'ordre de l'année : la
        marche dit l'ordre mieux qu'une rangée à plat, où rien ne distingue
        la 1re de la 6e — même lecture que la grille d'emploi du temps, dont
        les heures descendent au fil de la journée.

        Le retrait est en `clamp(..., vw, ...)` : six marches tiennent dans
        la largeur d'un téléphone sans jamais déborder (cf.
        tests/sequences-notes.mjs, qui vérifie l'absence de scroll
        horizontal à 390 px). Les trois interrupteurs s'empilent dans la
        carte plutôt que de s'aligner, pour la même raison.
      */}
      <ol className="flex flex-col gap-1.5">
        {sequences.map((sequence, index) => (
          <li
            key={sequence.id}
            style={{ marginInlineStart: `calc(${index} * clamp(0.375rem, 2vw, 1.5rem))` }}
          >
            <div
              className="inline-flex flex-col gap-1.5 rounded-lg border border-navy-100 bg-white px-2.5 py-1.5 text-sm shadow-soft"
              title={sequence.trimestre}
            >
              <label className="inline-flex items-center gap-2">
                <input
                  type="checkbox"
                  role="switch"
                  aria-label={t('notes.sequence_numero', { numero: index + 1 })}
                  checked={sequence.saisie_ouverte}
                  disabled={enCours}
                  onChange={(e) => saisie.mutate({ id: sequence.id, ouverte: e.target.checked })}
                  className="h-4 w-4 accent-green-600"
                />
                {sequence.saisie_ouverte ? <LockKeyholeOpen className="h-4 w-4 flex-none text-green-600" />
                  : <LockKeyhole className="h-4 w-4 flex-none text-red-500" />}
                <span className="whitespace-nowrap">{t('notes.sequence_numero', { numero: index + 1 })}</span>
                <span className="whitespace-nowrap text-xs text-navy-500">
                  {t(sequence.saisie_ouverte ? 'notes.ouverte' : 'notes.fermee')}
                </span>
              </label>

              <div className="flex flex-col gap-1 border-t border-navy-100 pt-1.5">
                <span className="flex items-center gap-1.5 text-[0.6875rem] font-semibold uppercase tracking-wide text-navy-400">
                  <Users className="h-3 w-3 flex-none" />
                  {t('notes.publication_familles')}
                </span>
                <PublicationSwitch
                  libelle={t('notes.notes_en_ligne')}
                  ariaLabel={t('notes.notes_en_ligne_sequence', { numero: index + 1 })}
                  actif={sequence.notes_publiees}
                  desactive={enCours}
                  icone={sequence.notes_publiees
                    ? <Eye className="h-4 w-4 flex-none text-green-600" />
                    : <EyeOff className="h-4 w-4 flex-none text-red-500" />}
                  onChange={(valeur) => publication.mutate({ id: sequence.id, champs: { notes_publiees: valeur } })}
                />
                <PublicationSwitch
                  libelle={t('notes.moyenne_rang')}
                  ariaLabel={t('notes.moyenne_rang_sequence', { numero: index + 1 })}
                  actif={sequence.classement_publie}
                  desactive={enCours}
                  icone={<Medal className={`h-4 w-4 flex-none ${sequence.classement_publie ? 'text-green-600' : 'text-navy-300'}`} />}
                  onChange={(valeur) => publication.mutate({ id: sequence.id, champs: { classement_publie: valeur } })}
                />
              </div>
            </div>
          </li>
        ))}
      </ol>
    </section>
  )
}

function PublicationSwitch({ libelle, ariaLabel, actif, desactive, icone, onChange }: {
  libelle: string
  ariaLabel: string
  actif: boolean
  desactive: boolean
  icone: React.ReactNode
  onChange: (valeur: boolean) => void
}) {
  const { t } = useTranslation()

  return (
    <label className="inline-flex items-center gap-2">
      <input
        type="checkbox"
        role="switch"
        aria-label={ariaLabel}
        checked={actif}
        disabled={desactive}
        onChange={(e) => onChange(e.target.checked)}
        className="h-4 w-4 accent-green-600"
      />
      {icone}
      <span className="whitespace-nowrap">{libelle}</span>
      <span className="whitespace-nowrap text-xs text-navy-500">
        {t(actif ? 'notes.visible' : 'notes.masquee')}
      </span>
    </label>
  )
}

import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useQueries, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronRight, Search } from 'lucide-react'
import { fetchCompetencesClasse, fetchTrimestresPourClasse, type ClasseCompetence } from '@/features/pedagogie/api'
import {
  fetchGrillePrimaire,
  sauvegarderNotesPrimaire,
  fetchAppreciationsSequencePrimaire,
  sauvegarderAppreciationsSequencePrimaire,
  autoriserModificationNotesPrimaire,
  LIBELLES_COMPOSANTES,
  type Composante,
  type GrillePrimaire,
  type NotePrimaireInput,
} from '@/features/primaire/api'
import { Input, Select, Textarea } from '@/shared/ui/Field'
import { Button } from '@/shared/ui/Button'
import { Table, Thead, Th, Tr, Td } from '@/shared/ui/Table'
import { Spinner, EmptyState } from '@/shared/ui/Feedback'
import { erreur, succes } from '@/shared/lib/alertes'
import type { ApiError } from '@/shared/types/api'
import { NoteInput, messageErreurNote } from '@/shared/ui/NoteInput'
import { AppreciationSequenceInput } from '@/shared/ui/AppreciationSequenceInput'
import { ImportExportBar } from '@/shared/ui/ImportExportBar'
import { useAuthStore } from '@/shared/store/authStore'
import { peutSaisirSequence } from '@/features/notes/saisieSequence'

/** Clé d'une cellule de la grille : élève × volet × séquence. */
function cle(eleveId: number, composante: Composante, sequenceId: number): string {
  return `${eleveId}|${composante}|${sequenceId}`
}

/**
 * Saisie des notes du primaire : contrairement au secondaire (une note par
 * séquence), une COMPÉTENCE se note ici sur plusieurs volets, chacun évalué à
 * chaque séquence du trimestre. La grille couvre donc tout le trimestre.
 *
 * On saisit la compétence et non ses matières : c'est elle que le bulletin
 * note, et l'enseignant renseigne un bloc au lieu d'une dizaine de lignes qui
 * aboutiraient au même endroit.
 */
export function NotesPrimaireTab({
  classeId,
  initialMatiereId,
  onBack,
}: {
  classeId: number
  /** Compétence déjà choisie ailleurs (ex. depuis « Remplissage des notes ») : saute la liste interne. */
  initialMatiereId?: number | null
  onBack?: () => void
}) {
  const { t } = useTranslation()
  const [searchQuery, setSearchQuery] = useState('')
  const [selectedMatiereId, setSelectedMatiereId] = useState<number | null>(null)

  const { data: affectations } = useQuery({
    queryKey: ['classe-competences', classeId],
    queryFn: () => fetchCompetencesClasse(classeId),
  })

  const filteredMatieres = affectations?.filter((a) =>
    (a.competence?.label_fr ?? '').toLowerCase().includes(searchQuery.toLowerCase())
  )

  const controleExterne = initialMatiereId != null

  if (controleExterne) {
    if (!affectations) return <Spinner />

    const matiere = affectations.find((a) => a.classe_competence_id === initialMatiereId)
    return (
      <div className="flex flex-col gap-4">
        <button
          onClick={onBack}
          className="flex items-center gap-2 text-sm text-navy-600 hover:text-navy-800 font-medium"
        >
          ← {t('common.back')}
        </button>
        <NotesPrimaireDetail classeId={classeId} classeMatiereId={initialMatiereId} matiere={matiere} />
      </div>
    )
  }

  if (selectedMatiereId && affectations) {
    // Afficher la vue détaillée de saisie de notes
    const matiere = affectations.find((a) => a.classe_competence_id === selectedMatiereId)
    return (
      <div className="flex flex-col gap-4">
        <button
          onClick={() => setSelectedMatiereId(null)}
          className="flex items-center gap-2 text-sm text-navy-600 hover:text-navy-800 font-medium"
        >
          ← {t('common.back')}
        </button>
        <NotesPrimaireDetail classeId={classeId} classeMatiereId={selectedMatiereId} matiere={matiere} />
      </div>
    )
  }

  return (
    <div className="flex flex-col gap-4">
      <Input
        placeholder={t('common.search')}
        value={searchQuery}
        onChange={(e) => setSearchQuery(e.target.value)}
        icon={Search}
      />

      {!filteredMatieres || filteredMatieres.length === 0 ? (
        <EmptyState label={searchQuery ? t('common.no_results') : t('competences.aucune_dans_classe')} />
      ) : (
        <Table>
          <Thead>
            <tr>
              <Th>{t('competences.title')}</Th>
              <Th className="text-center">{t('common.actions')}</Th>
            </tr>
          </Thead>
          <tbody>
            {filteredMatieres.map((affectation) => (
              <Tr key={affectation.classe_competence_id}>
                <Td className="font-medium">{affectation.competence?.label_fr ?? '—'}</Td>
                <Td className="text-center">
                  <button
                    onClick={() => setSelectedMatiereId(affectation.classe_competence_id)}
                    className="inline-flex items-center gap-1 rounded-lg px-3 py-2 text-sm font-medium text-navy-600 hover:bg-navy-50 transition-colors"
                  >
                    {t('notes.saisir')}
                    <ChevronRight className="h-4 w-4" />
                  </button>
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
    </div>
  )
}

export interface NotesPrimaireDetailProps {
  classeId: number
  /** Attribution de la compétence à la classe : c'est elle qui porte les notes. */
  classeMatiereId: number
  matiere: ClasseCompetence | undefined
}

export function NotesPrimaireDetail({ classeId, classeMatiereId, matiere }: NotesPrimaireDetailProps) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const can = useAuthStore((s) => s.can)
  const [trimestreId, setTrimestreId] = useState<number | ''>('')
  const [valeurs, setValeurs] = useState<Record<string, string>>({})
  const [observations, setObservations] = useState<Record<number, string>>({})
  // appreciations[eleve_id][sequence_id] — uniquement les deux premières séquences du trimestre (point 16).
  const [appreciationsSeq, setAppreciationsSeq] = useState<Record<number, Record<number, string>>>({})
  const [submitting, setSubmitting] = useState(false)
  const [sequenceAutoriserId, setSequenceAutoriserId] = useState<number | ''>('')
  const [autorisationEnCours, setAutorisationEnCours] = useState(false)

  const { data: trimestres } = useQuery({
    queryKey: ['trimestres', classeId],
    queryFn: () => fetchTrimestresPourClasse(classeId),
    refetchInterval: 15000,
  })

  const trimestreActif = trimestres?.find((tr) => tr.is_active) ?? trimestres?.[0]

  useEffect(() => {
    if (!trimestreId && trimestreActif) setTrimestreId(trimestreActif.id)
  }, [trimestreActif, trimestreId])

  const { data: grille, isLoading } = useQuery({
    queryKey: ['grille-primaire', classeMatiereId, trimestreId],
    queryFn: () => fetchGrillePrimaire(Number(classeMatiereId), Number(trimestreId)),
    enabled: !!trimestreId,
  })
  const trimestreChoisi = trimestres?.find((tr) => tr.id === Number(trimestreId))
  const peutModifier = (sequence: GrillePrimaire['sequences'][number]) => peutSaisirSequence(
    user, trimestreChoisi?.sequences.find((s) => s.id === sequence.id) ?? sequence,
    trimestreChoisi?.is_active === true,
  )
  const sequencesEditables = grille?.sequences.filter(peutModifier) ?? []

  // L'appréciation de séquence ne porte que sur la 1re et la 2e séquence du
  // trimestre — toujours les deux premières de la liste (cf. point 16).
  const sequencesAppreciables = grille?.sequences.slice(0, 2) ?? []
  const appreciationsQueries = useQueries({
    queries: sequencesAppreciables.map((s) => ({
      queryKey: ['grille-appreciations-primaire', classeMatiereId, s.id],
      queryFn: () => fetchAppreciationsSequencePrimaire(Number(classeMatiereId), s.id),
      enabled: !!grille,
    })),
  })
  const appreciationsSignature = appreciationsQueries.map((q) => q.dataUpdatedAt).join(',')

  useEffect(() => {
    if (!grille) return
    const suivant: Record<number, Record<number, string>> = {}
    appreciationsQueries.forEach((requete, index) => {
      const sequenceId = sequencesAppreciables[index]?.id
      if (!sequenceId || !requete.data) return
      for (const ligne of requete.data) {
        suivant[ligne.eleve_id] = { ...(suivant[ligne.eleve_id] ?? {}), [sequenceId]: ligne.texte ?? '' }
      }
    })
    setAppreciationsSeq(suivant)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [grille, appreciationsSignature])

  useEffect(() => {
    if (!grille) return

    // Les deux modes partagent la même carte de cellules : au primaire elle
    // porte une note, en maternelle l'identifiant du niveau coché.
    const initial: Record<string, string> = {}
    const initialObservations: Record<number, string> = {}
    for (const ligne of grille.lignes) {
      initialObservations[ligne.eleve_id] = ligne.observation ?? ''
      for (const composante of grille.composantes) {
        for (const sequence of grille.sequences) {
          const valeur =
            grille.mode === 'appreciation'
              ? ligne.appreciations?.[composante]?.[sequence.id]
              : ligne.notes[composante]?.[sequence.id]
          initial[cle(ligne.eleve_id, composante, sequence.id)] = valeur !== null && valeur !== undefined ? String(valeur) : ''
        }
      }
    }
    setValeurs(initial)
    setObservations(initialObservations)
  }, [grille])

  useEffect(() => {
    if (sequenceAutoriserId === '' && grille && grille.sequences.length > 0) {
      setSequenceAutoriserId(grille.sequences[0].id)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [grille?.sequences.map((s) => s.id).join(',')])

  const autoriserModification = async () => {
    if (sequenceAutoriserId === '') return
    setAutorisationEnCours(true)
    try {
      await autoriserModificationNotesPrimaire(Number(classeMatiereId), sequenceAutoriserId)
      succes(t('notes.autoriser_ok'))
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setAutorisationEnCours(false)
    }
  }

  const notesInvalides =
    grille !== undefined &&
    grille.mode !== 'appreciation' &&
    grille.lignes.some((ligne) =>
      grille.composantes.some((composante) =>
        sequencesEditables.some(
          (sequence) =>
            messageErreurNote(valeurs[cle(ligne.eleve_id, composante, sequence.id)] ?? '', grille.repartition[composante]) !== undefined,
        ),
      ),
    )

  const handleSave = async () => {
    if (!grille || notesInvalides || sequencesEditables.length === 0) return

    setSubmitting(true)
    try {
      const notes: NotePrimaireInput[] = []
      for (const ligne of grille.lignes) {
        for (const composante of grille.composantes) {
          for (const sequence of sequencesEditables) {
            const brut = valeurs[cle(ligne.eleve_id, composante, sequence.id)] ?? ''
            const vide = brut.trim() === ''

            notes.push({
              eleve_id: ligne.eleve_id,
              sequence_id: sequence.id,
              composante,
              observation: observations[ligne.eleve_id] ?? '',
              ...(grille.mode === 'appreciation'
                ? { appreciation_id: vide ? null : Number(brut) }
                : { valeur: vide ? null : Number(brut) }),
            })
          }
        }
      }

      const resultat = await sauvegarderNotesPrimaire(Number(classeMatiereId), notes)

      // Seules les deux premières séquences du trimestre portent une
      // appréciation, et seulement si elles sont encore ouvertes (point 16).
      for (const sequence of sequencesAppreciables) {
        if (!sequencesEditables.some((s) => s.id === sequence.id)) continue
        const appreciationsPayload = grille.lignes.map((ligne) => ({
          eleve_id: ligne.eleve_id,
          texte: (appreciationsSeq[ligne.eleve_id]?.[sequence.id] ?? '').trim() || null,
        }))
        await sauvegarderAppreciationsSequencePrimaire(Number(classeMatiereId), sequence.id, appreciationsPayload)
        queryClient.invalidateQueries({ queryKey: ['grille-appreciations-primaire', classeMatiereId, sequence.id] })
      }

      succes(t('notes.saved', { count: resultat.saved }))
      queryClient.invalidateQueries({ queryKey: ['grille-primaire', classeMatiereId, trimestreId] })
    } catch (err) {
      const apiError = err as ApiError
      const premiereErreurChamp = apiError.errors ? Object.values(apiError.errors)[0]?.[0] : undefined
      erreur(premiereErreurChamp ?? apiError.message)
      await queryClient.invalidateQueries({ queryKey: ['trimestres', classeId] })
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="flex flex-col gap-4">
      <div className="p-4 bg-cream-50 rounded-lg border border-navy-100">
        <h3 className="text-lg font-semibold text-navy-900">{matiere?.competence?.label_fr ?? '—'}</h3>
        <p className="text-sm text-navy-500">
          {grille ? t('competences.sur_bareme', { bareme: grille.bareme }) : '—'}
        </p>
      </div>

      <div className="flex flex-wrap items-end gap-3">
        <Select
          label={t('notes.trimestre')}
          value={trimestreId}
          onChange={(e) => setTrimestreId(e.target.value ? Number(e.target.value) : '')}
        >
          {trimestres?.map((tr) => (
            <option key={tr.id} value={tr.id}>
              {tr.libelle}
            </option>
          ))}
        </Select>

        {grille && trimestreId && (
          <ImportExportBar
            // Trois issues devant un conflit : renoncer, remplacer, ou ne
            // remplir que les cellules encore vides.
            autoriseCompleter
            titreImport={t('notes.import_title')}
            importUrl={`classe-competences/${classeMatiereId}/notes-primaire/import`}
            exportUrl={`classe-competences/${classeMatiereId}/notes-primaire/export`}
            modeleUrl={`classe-competences/${classeMatiereId}/notes-primaire/modele`}
            colonnes={[
              'Matricule',
              'Nom complet',
              ...grille.composantes.flatMap((c) => grille.sequences.map((_s, i) => `${LIBELLES_COMPOSANTES[c]} S${i + 1}`)),
            ]}
            nomFichier={`notes-${matiere?.competence?.label_fr ?? 'competence'}`}
            exportParams={{ trimestre_id: trimestreId }}
            extraFields={{ trimestre_id: trimestreId }}
            peutImporter={can('notes.create') && sequencesEditables.length > 0}
            onImported={() => queryClient.invalidateQueries({ queryKey: ['grille-primaire', classeMatiereId, trimestreId] })}
          />
        )}

        {grille && grille.sequences.length > 0 && can('notes.autoriser') && (
          <>
            <Select
              label={t('notes.sequence')}
              value={sequenceAutoriserId}
              onChange={(e) => setSequenceAutoriserId(e.target.value ? Number(e.target.value) : '')}
              className="max-w-40"
            >
              {grille.sequences.map((s, index) => (
                <option key={s.id} value={s.id}>
                  S{index + 1}
                </option>
              ))}
            </Select>
            <Button type="button" variant="secondary" onClick={autoriserModification} disabled={autorisationEnCours}>
              {t('notes.autoriser')}
            </Button>
          </>
        )}
      </div>

      {isLoading || !grille ? (
        <Spinner />
      ) : grille.mode === 'appreciation' ? (
        <>
          <GrilleAppreciations
            grille={grille}
            valeurs={valeurs}
            observations={observations}
            observationEditable={sequencesEditables.length > 0}
            onChange={setValeurs}
            onObservationChange={setObservations}
            peutModifier={peutModifier}
          />

          <div className="flex items-center gap-3">
            <Button onClick={handleSave} disabled={submitting || sequencesEditables.length === 0}>
              {t('common.save')}
            </Button>
          </div>
        </>
      ) : (
        <>
          <p className="text-sm text-navy-500">
            {t('notes.bareme_hint', {
              bareme: grille.bareme,
              repartition: grille.composantes
                .map((c) => `${LIBELLES_COMPOSANTES[c]} /${grille.repartition[c]}`)
                .join(' · '),
            })}{' '}
            <span className="font-semibold">· Total volets: {grille.composantes.length}</span>
          </p>

          <div className="overflow-x-auto rounded-2xl border border-navy-100/70 bg-white shadow-card">
            <table className="w-full min-w-[45rem] border-collapse text-sm">
              <thead className="bg-cream-100/70 text-xs font-semibold uppercase tracking-wide text-navy-500">
                <tr>
                  <th rowSpan={2} className="border-b border-navy-100 px-4 py-2 text-left">
                    {t('eleves.nom_complet')}
                  </th>
                  {grille.composantes.map((composante) => (
                    <th
                      key={composante}
                      colSpan={grille.sequences.length}
                      className="border-b border-l border-navy-100 px-3 py-2 text-center"
                    >
                      {LIBELLES_COMPOSANTES[composante]}
                      <span className="block text-[0.625rem] font-normal normal-case text-navy-400">
                        / {grille.repartition[composante]}
                      </span>
                    </th>
                  ))}
                  <th
                    colSpan={grille.sequences.length + 1}
                    className="border-b border-l border-navy-100 px-3 py-2 text-center"
                  >
                    Totaux
                  </th>
                  {sequencesAppreciables.map((sequence, index) => (
                    <th key={`appreciation-${sequence.id}`} rowSpan={2} className="border-b border-l border-navy-100 px-3 py-2 text-left">
                      {t('notes.appreciation_sequence')} S{index + 1}
                    </th>
                  ))}
                  <th rowSpan={2} className="border-b border-l border-navy-100 px-3 py-2 text-left">
                    {t('notes.observation')}
                  </th>
                </tr>
                <tr>
                  {grille.composantes.map((composante) =>
                    grille.sequences.map((sequence, index) => (
                      <th
                        key={`${composante}-${sequence.id}`}
                        className={`border-b border-navy-100 px-2 py-1.5 text-center text-[0.6875rem] font-medium ${index === 0 ? 'border-l' : ''
                          }`}
                      >
                        S{index + 1}
                        {!peutModifier(sequence) && <span className="block">{t('notes.fermee')}</span>}
                      </th>
                    )),
                  )}
                  {grille.sequences.map((sequence, index) => (
                    <th
                      key={`total-${sequence.id}`}
                      className={`border-b border-navy-100 px-2 py-1.5 text-center text-[0.6875rem] font-medium ${index === 0 ? 'border-l' : ''
                        }`}
                    >
                      Total S{index + 1}
                    </th>
                  ))}
                  <th className="border-b border-l border-navy-100 px-2 py-1.5 text-center text-[0.6875rem] font-medium">
                    Total Trimestre
                  </th>
                </tr>
              </thead>
              <tbody>
                {grille.lignes.map((ligne) => {
                  // Calculer les totaux par séquence
                  const totauxParSequence = grille.sequences.map((sequence) => {
                    return grille.composantes.reduce((sum, composante) => {
                      const valeur = valeurs[cle(ligne.eleve_id, composante, sequence.id)] ?? ''
                      return sum + (valeur.trim() === '' ? 0 : Number(valeur) || 0)
                    }, 0)
                  })

                  // Calculer le total trimestre : somme divisée par le nombre de séquences
                  const noteTotalTrimestre =
                    totauxParSequence.reduce((sum, total) => sum + total, 0) / grille.sequences.length

                  return (
                    <tr key={ligne.eleve_id} className="border-t border-navy-50 hover:bg-cream-50/80">
                      <td className="px-4 py-2 font-medium text-navy-800">{ligne.nom_complet}</td>
                      {grille.composantes.map((composante) =>
                        grille.sequences.map((sequence, index) => (
                          <td
                            key={`${composante}-${sequence.id}`}
                            className={`px-1.5 py-1.5 text-center ${index === 0 ? 'border-l border-navy-50' : ''}`}
                          >
                            <NoteInput
                              max={grille.repartition[composante]}
                              readOnly={!peutModifier(sequence)}
                              value={valeurs[cle(ligne.eleve_id, composante, sequence.id)] ?? ''}
                              onChange={(v) =>
                                setValeurs((val) => ({
                                  ...val,
                                  [cle(ligne.eleve_id, composante, sequence.id)]: v,
                                }))
                              }
                              className="w-16 px-1.5 py-1 text-center"
                            />
                          </td>
                        )),
                      )}
                      {totauxParSequence.map((total, index) => (
                        <td
                          key={`total-seq-${index}`}
                          className={`border-l border-navy-50 px-2 py-2 text-center font-semibold text-navy-900 ${index === 0 ? 'border-l-2' : ''
                            }`}
                        >
                          {total.toFixed(2)}
                        </td>
                      ))}
                      <td className="border-l-2 border-navy-100 px-3 py-2 text-center font-bold text-navy-900 bg-cream-100/50">
                        {noteTotalTrimestre.toFixed(2)}
                      </td>
                      {sequencesAppreciables.map((sequence) => (
                        <td key={`appreciation-${sequence.id}`} className="border-l border-navy-50 px-2 py-1.5">
                          <AppreciationSequenceInput
                            readOnly={!peutModifier(sequence)}
                            value={appreciationsSeq[ligne.eleve_id]?.[sequence.id] ?? ''}
                            onChange={(v) =>
                              setAppreciationsSeq((prev) => ({ ...prev, [ligne.eleve_id]: { ...prev[ligne.eleve_id], [sequence.id]: v } }))
                            }
                            eleveLabel={ligne.nom_complet}
                            className="w-32"
                          />
                        </td>
                      ))}
                      <td className="border-l border-navy-50 px-2 py-1.5">
                        <Textarea
                          aria-label={`${t('notes.observation')} - ${ligne.nom_complet}`}
                          placeholder={t('notes.observation_placeholder')}
                          rows={2}
                          maxLength={2000}
                          disabled={sequencesEditables.length === 0}
                          value={observations[ligne.eleve_id] ?? ''}
                          onChange={(event) =>
                            setObservations((precedent) => ({ ...precedent, [ligne.eleve_id]: event.target.value }))
                          }
                          className="min-w-52"
                        />
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>

          <div className="flex items-center gap-3">
            <Button onClick={handleSave} disabled={submitting || notesInvalides || sequencesEditables.length === 0}>
              {t('common.save')}
            </Button>
            {notesInvalides && (
              <span className="text-sm font-medium text-red-500">Corrigez les notes hors barème avant d'enregistrer.</span>
            )}
          </div>
        </>
      )}
    </div>
  )
}

/**
 * Grille de la maternelle : on ne saisit pas de chiffre, on coche un visage.
 *
 * Une ligne par élève et par volet — c'est la lecture du bulletin officiel, qui
 * détaille l'oral, l'écrit, la pratique et le savoir-être sous chaque activité.
 * Chaque cellule offre les niveaux du référentiel de l'école ; le niveau retenu
 * s'affiche dans sa couleur, exactement celle que prendra la case du bulletin.
 */
function GrilleAppreciations({
  grille,
  valeurs,
  observations,
  observationEditable,
  onChange,
  onObservationChange,
  peutModifier,
}: {
  grille: GrillePrimaire
  valeurs: Record<string, string>
  observations: Record<number, string>
  observationEditable: boolean
  onChange: (maj: (v: Record<string, string>) => Record<string, string>) => void
  onObservationChange: (maj: (v: Record<number, string>) => Record<number, string>) => void
  peutModifier: (sequence: GrillePrimaire['sequences'][number]) => boolean
}) {
  const { t } = useTranslation()

  if (grille.appreciations.length === 0) {
    return <EmptyState label={t('appreciations.aucun_niveau')} />
  }

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-3 rounded-xl border border-navy-100 bg-cream-50/60 px-3.5 py-2.5">
        <span className="text-xs font-semibold uppercase tracking-wide text-navy-500">
          {t('appreciations.legende')}
        </span>
        {grille.appreciations.map((appreciation) => (
          <span key={appreciation.id} className="flex items-center gap-1.5 text-xs text-navy-600">
            <span className="h-3 w-3 rounded" style={{ backgroundColor: appreciation.couleur }} />
            {appreciation.emoji} {appreciation.label_fr}
          </span>
        ))}
      </div>

      <div className="overflow-x-auto rounded-2xl border border-navy-100/70 bg-white shadow-card">
        <table className="w-full min-w-[45rem] border-collapse text-sm">
          <thead className="bg-cream-100/70 text-xs font-semibold uppercase tracking-wide text-navy-500">
            <tr>
              <th className="border-b border-navy-100 px-4 py-2 text-left">{t('eleves.nom_complet')}</th>
              <th className="border-b border-l border-navy-100 px-3 py-2 text-left">
                {t('appreciations.volet')}
              </th>
              {grille.sequences.map((sequence, index) => (
                <th key={sequence.id} className="border-b border-l border-navy-100 px-3 py-2 text-center">
                  S{index + 1}
                  {!peutModifier(sequence) && <span className="block text-[0.625rem] font-normal">{t('notes.fermee')}</span>}
                </th>
              ))}
              <th className="border-b border-l border-navy-100 px-3 py-2 text-left">
                {t('notes.observation')}
              </th>
            </tr>
          </thead>
          <tbody>
            {grille.lignes.map((ligne) =>
              grille.composantes.map((composante, indexVolet) => (
                <tr
                  key={`${ligne.eleve_id}-${composante}`}
                  className={indexVolet === 0 ? 'border-t-2 border-navy-100' : 'border-t border-navy-50'}
                >
                  {indexVolet === 0 && (
                    <td
                      rowSpan={grille.composantes.length}
                      className="px-4 py-2 align-top font-medium text-navy-800"
                    >
                      {ligne.nom_complet}
                    </td>
                  )}
                  <td className="border-l border-navy-50 px-3 py-1.5 text-navy-600">
                    {LIBELLES_COMPOSANTES[composante]}
                  </td>
                  {grille.sequences.map((sequence) => {
                    const cleCellule = cle(ligne.eleve_id, composante, sequence.id)
                    const choisi = valeurs[cleCellule] ?? ''

                    return (
                      <td key={sequence.id} data-cellule={cleCellule} className="border-l border-navy-50 px-2 py-1.5">
                        <div className="flex items-center justify-center gap-1">
                          {grille.appreciations.map((appreciation) => {
                            const actif = choisi === String(appreciation.id)

                            return (
                              <button
                                key={appreciation.id}
                                type="button"
                                title={appreciation.label_fr}
                                // Bouton bascule : son état coché doit s'entendre
                                // au lecteur d'écran, le fond coloré ne le dit pas.
                                aria-pressed={actif}
                                // Recliquer le niveau déjà coché l'efface : c'est
                                // le seul moyen de revenir à « non évalué ».
                                disabled={!peutModifier(sequence)}
                                aria-readonly={!peutModifier(sequence)}
                                onClick={() =>
                                  onChange((v) => ({ ...v, [cleCellule]: actif ? '' : String(appreciation.id) }))
                                }
                                style={actif ? { backgroundColor: appreciation.couleur, borderColor: appreciation.couleur } : undefined}
                                className={`flex h-7 w-7 items-center justify-center rounded-lg border text-base transition-colors ${
                                  actif
                                    ? 'border-transparent shadow-soft'
                                    : 'border-navy-200 bg-white opacity-45 hover:opacity-100'
                                }`}
                              >
                                {appreciation.emoji ?? appreciation.label_fr.slice(0, 1)}
                              </button>
                            )
                          })}
                        </div>
                      </td>
                    )
                  })}
                  {indexVolet === 0 && (
                    <td rowSpan={grille.composantes.length} className="border-l border-navy-50 px-2 py-1.5 align-top">
                      <Textarea
                        aria-label={`${t('notes.observation')} - ${ligne.nom_complet}`}
                        placeholder={t('notes.observation_placeholder')}
                        rows={3}
                        maxLength={2000}
                        disabled={!observationEditable}
                        value={observations[ligne.eleve_id] ?? ''}
                        onChange={(event) =>
                          onObservationChange((precedent) => ({ ...precedent, [ligne.eleve_id]: event.target.value }))
                        }
                        className="min-w-52"
                      />
                    </td>
                  )}
                </tr>
              )),
            )}
          </tbody>
        </table>
      </div>
    </div>
  )
}

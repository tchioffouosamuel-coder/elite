import { useState, type FormEvent } from 'react'
import { clsx } from 'clsx'
import { useTranslation } from 'react-i18next'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Archive, ArchiveRestore, Copy, Download, Pencil, Plus, Search, Target, Trash2, Upload, UserCog, Users } from 'lucide-react'
import {
  fetchClasseMatieres,
  fetchMatiereClasses,
  affecterMatiere,
  modifierAffectation,
  retirerMatiere,
  copierAffectations,
  batchEnseignantAffectations,
  fetchMatieres,
  fetchCompetencesClasse,
  modifierAttributionCompetence,
  retirerCompetenceClasse,
  copierCompetencesClasse,
  batchRetirerCompetencesClasse,
  type ClasseMatiere,
  type ClasseMatiereUpdatePayload,
  type ClasseCompetence,
} from '@/features/pedagogie/api'
import type { ClasseMatierePayload } from '@/features/pedagogie/api'
import { fetchPersonnels } from '@/features/personnel/api'
import { LIBELLES_COMPOSANTES, type Composante } from '@/features/primaire/api'
import { fetchClasses, type Classe } from '@/features/classes/api'
import { useAuthStore } from '@/shared/store/authStore'
import { Button } from '@/shared/ui/Button'
import { Input, Select, Textarea } from '@/shared/ui/Field'
import { DataTable, type Colonne } from '@/shared/ui/DataTable'
import { Spinner, EmptyState } from '@/shared/ui/Feedback'
import { ImportModal } from '@/shared/ui/ImportModal'
import { Modal } from '@/shared/ui/Modal'
import { AttribuerCompetencesModal } from '@/features/pedagogie/pages/AttribuerCompetencesModal'
import {
  BaremeCompetenceFields,
  baremeInitial,
  payloadBareme,
  type BaremeSaisi,
} from '@/features/pedagogie/pages/BaremeCompetenceFields'
import { confirmerSuppression, erreur, succes } from '@/shared/lib/alertes'
import { telechargerFichier } from '@/shared/lib/download'
import { estSecondaire, type TypeEcole } from '@/shared/lib/ecole'
import type { ApiError } from '@/shared/types/api'
import { TroncCommunApresAffectationModal, type PropositionTroncCommun } from '@/features/pedagogie/pages/TroncCommunApresAffectationModal'

function suffixeNiveauClasse(nom: string): string {
  return nom.trim().split(/\s+/).pop()?.toUpperCase() ?? ''
}

/**
 * Les compétences évaluées d'une matière tiennent dans une seule colonne
 * texte, séparées par « | » — c'est ce que le bulletin découpe pour en faire
 * ses puces (cf. `BulletinService::lignes()`). On les saisit une par ligne :
 * personne n'a à connaître le séparateur.
 */
function competencesEnLignes(valeur?: string | null): string {
  return (valeur ?? '')
    .split('|')
    .map((c) => c.trim())
    .filter(Boolean)
    .join('\n')
}

function competencesEnTexte(lignes: string): string | null {
  const items = lignes
    .split('\n')
    .map((c) => c.trim())
    .filter(Boolean)

  return items.length > 0 ? items.join(' | ') : null
}

const AIDE_COMPETENCES =
  'Une compétence par ligne, deux ou trois au plus : elles s’impriment sous la matière dans la colonne « Compétences évaluées » du bulletin, et chaque ligne de plus allonge le tableau de notes.'

export function AffectationsTab({
  classeId,
  titulaireId,
  ecoleType,
}: {
  classeId: number
  titulaireId?: number | null
  ecoleType?: TypeEcole | null
}) {
  const { t } = useTranslation()
  const can = useAuthStore((s) => s.can)
  const canAny = useAuthStore((s) => s.canAny)
  const queryClient = useQueryClient()
  const [showForm, setShowForm] = useState(false)
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set())
  const [affectationEnEdition, setAffectationEnEdition] = useState<ClasseMatiere | null>(null)
  const [showCopyModal, setShowCopyModal] = useState(false)
  const [showImport, setShowImport] = useState(false)
  const [showCompetences, setShowCompetences] = useState(false)
  const [enseignantEnMasse, setEnseignantEnMasse] = useState(false)
  const [rechercheMatiere, setRechercheMatiere] = useState('')
  const [competenceEnEdition, setCompetenceEnEdition] = useState<ClasseCompetence | null>(null)
  // Sélection de la table des compétences — distincte de celle des matières :
  // les deux tables ne s'affichent jamais ensemble, mais leurs identifiants
  // viennent de tables différentes et ne doivent pas se mélanger.
  const [competencesSelectionnees, setCompetencesSelectionnees] = useState<Set<number>>(new Set())
  const [showCopieCompetences, setShowCopieCompetences] = useState(false)
  const [showSuppressionCompetences, setShowSuppressionCompetences] = useState(false)
  // Compétence dont la suppression est bloquée par des notes existantes :
  // le modal de confirmation par mot de passe prend le relai plutôt que le
  // toast d'erreur générique.
  const [competenceASupprimerAvecMotDePasse, setCompetenceASupprimerAvecMotDePasse] = useState<ClasseCompetence | null>(null)
  const [propositionsTroncCommun, setPropositionsTroncCommun] = useState<PropositionTroncCommun[]>([])

  // Le primaire et la maternelle ne pondèrent pas les matières : la moyenne se
  // calcule sur les barèmes des volets, pas sur des coefficients. On garde la
  // valeur 1 côté payload (l'API l'exige) mais on ne la montre nulle part.
  const secondaire = estSecondaire(ecoleType)

  // Au secondaire l'unité affectée est la matière (`classe_matieres`) ; au
  // primaire et en maternelle c'est la compétence (`classe_competences`), dont
  // les matières s'installent d'office — cf. CompetenceAttributionService.
  // Chaque cycle ne charge donc que ce qu'il affiche réellement.
  const { data: affectations, isLoading } = useQuery({
    queryKey: ['classe-matieres', classeId],
    queryFn: () => fetchClasseMatieres(classeId),
    enabled: secondaire,
  })
  const { data: competencesClasse, isLoading: isLoadingCompetences } = useQuery({
    queryKey: ['classe-competences', classeId],
    queryFn: () => fetchCompetencesClasse(classeId),
    enabled: !secondaire,
  })
  const { data: matieres } = useQuery({ queryKey: ['matieres'], queryFn: fetchMatieres, enabled: secondaire })
  // Uniquement pour le select « Enseignant » du formulaire d'affectation, réservé
  // à qui peut gérer — un titulaire en lecture seule n'a pas le privilège
  // « Consulter le personnel » et n'a de toute façon pas accès à ce formulaire.
  const { data: personnels } = useQuery({
    queryKey: ['personnels', 'all'],
    queryFn: () => fetchPersonnels({ per_page: 100 }),
    enabled: canAny('affectations.create|affectations.update'),
  })

  // Au primaire et en maternelle, le titulaire tient seul la classe : on
  // présélectionne son nom pour éviter de le resaisir à chaque matière.
  const { register, handleSubmit, reset } = useForm<ClasseMatierePayload>({
    defaultValues: { coefficient: 1, groupe: 1, personnel_id: !secondaire ? titulaireId : undefined },
  })

  const affectedIds = new Set(affectations?.map((a) => a.matiere.id))
  const matieresDisponibles = matieres?.filter((m) => !affectedIds.has(m.id)) ?? []
  const matieresDisponiblesFiltrees = matieresDisponibles.filter((matiere) =>
    matiere.nom.toLowerCase().includes(rechercheMatiere.trim().toLowerCase()),
  )

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['classe-matieres', classeId] })
  const invalidateCompetences = () => queryClient.invalidateQueries({ queryKey: ['classe-competences', classeId] })

  const basculerSelection = (id: number) =>
    setSelectedIds((courant) => {
      const suivant = new Set(courant)
      suivant.has(id) ? suivant.delete(id) : suivant.add(id)
      return suivant
    })

  const selectionnerTout = () => {
    if (!affectations) return

    if (selectedIds.size === affectations.length && affectations.length > 0) {
      setSelectedIds(new Set())
      return
    }

    setSelectedIds(new Set(affectations.map((a) => a.id)))
  }

  const basculerCompetence = (id: number) =>
    setCompetencesSelectionnees((courant) => {
      const suivant = new Set(courant)
      suivant.has(id) ? suivant.delete(id) : suivant.add(id)
      return suivant
    })

  const selectionnerToutesCompetences = () => {
    if (!competencesClasse) return

    if (competencesSelectionnees.size === competencesClasse.length && competencesClasse.length > 0) {
      setCompetencesSelectionnees(new Set())
      return
    }

    setCompetencesSelectionnees(new Set(competencesClasse.map((a) => a.classe_competence_id)))
  }

  const retirerAffectation = async (id: number, nom: string) => {
    if (!(await confirmerSuppression(`l'affectation de ${nom}`, 'Les notes déjà saisies pour cette matière seront également retirées du bulletin.'))) return

    await retirerMatiere(id)
    setSelectedIds((courant) => {
      const suivant = new Set(courant)
      suivant.delete(id)
      return suivant
    })
    invalidate()
    succes('Affectation retirée.')
  }

  const retirerCompetence = async (attribution: ClasseCompetence) => {
    if (
      !(await confirmerSuppression(
        `la compétence ${attribution.competence?.label_fr ?? ''}`,
        'Les matières installées par cette compétence dans la classe seront également retirées.',
      ))
    )
      return

    try {
      await retirerCompetenceClasse(attribution.classe_competence_id)
      invalidateCompetences()
      succes('Compétence retirée de la classe.')
    } catch (err) {
      const apiErr = err as ApiError
      // 409 : des notes existent déjà — l'API demande une confirmation par
      // mot de passe plutôt que de bloquer l'opération à sec.
      if (apiErr.status === 409) {
        setCompetenceASupprimerAvecMotDePasse(attribution)
        return
      }
      erreur(apiErr.message)
    }
  }

  const archiverCompetence = async (attribution: ClasseCompetence) => {
    const nouveauStatut = attribution.statut === 'actif' ? 'inactif' : 'actif'

    try {
      await modifierAttributionCompetence(attribution.classe_competence_id, { statut: nouveauStatut })
      invalidateCompetences()
      succes(nouveauStatut === 'inactif' ? 'Compétence archivée.' : 'Compétence réactivée.')
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  const supprimerSelection = async () => {
    const ids = Array.from(selectedIds)
    if (ids.length === 0) return

    const ok = await confirmerSuppression(`${ids.length} affectation(s)`)
    if (!ok) return

    try {
      await Promise.all(ids.map((id) => retirerMatiere(id)))
      setSelectedIds(new Set())
      invalidate()
      succes(`${ids.length} affectation(s) retirée(s).`)
    } catch {
      erreur('Impossible de supprimer les affectations sélectionnées.')
    }
  }

  const onSubmit = async (values: ClasseMatierePayload) => {
    const affectation = await affecterMatiere(classeId, {
      ...values,
      matiere_id: Number(values.matiere_id),
      personnel_id: values.personnel_id ? Number(values.personnel_id) : null,
      coefficient: secondaire ? Number(values.coefficient) : 1,
      quota_horaire: values.quota_horaire ? Number(values.quota_horaire) : null,
      groupe: Number(values.groupe) || 1,
      competences: competencesEnTexte(String(values.competences ?? '')),
    })
    succes('Matière affectée à la classe.')

    if (affectation.enseignant?.id) {
      const affectationsMatiere = await fetchMatiereClasses(affectation.matiere.id)
      const classeActuelle = affectationsMatiere.find((item) => item.classe?.id === classeId)?.classe
      const suffixeActuel = classeActuelle ? suffixeNiveauClasse(classeActuelle.nom) : ''
      const eligibles = affectationsMatiere.filter((item) =>
        item.enseignant?.id === affectation.enseignant?.id
        && item.classe
        && suffixeNiveauClasse(item.classe.nom) === suffixeActuel,
      )

      if (eligibles.length >= 2) {
        setPropositionsTroncCommun([{
          id: `${affectation.matiere.id}-${affectation.enseignant.id}`,
          matiereId: affectation.matiere.id,
          matiere: affectation.matiere.nom,
          personnelId: affectation.enseignant.id,
          enseignant: affectation.enseignant.nom_complet,
          classes: eligibles,
        }])
      }
    }

    reset()
    setShowForm(false)
    invalidate()
  }

  const colonnes: Colonne<ClasseMatiere>[] =
    affectations
      ? [
        ...(canAny('affectations.create|affectations.update|affectations.delete')
          ? [
            {
              cle: 'selection',
              entete: (
                <div className="flex justify-center">
                  <input
                    type="checkbox"
                    checked={affectations.length > 0 && selectedIds.size === affectations.length}
                    onChange={selectionnerTout}
                    className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                    aria-label="Tout sélectionner"
                  />
                </div>
              ),
              cellule: (a: ClasseMatiere) => (
                <div className="flex justify-center">
                  <input
                    type="checkbox"
                    checked={selectedIds.has(a.id)}
                    onChange={() => basculerSelection(a.id)}
                    className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                    aria-label={`Sélectionner ${a.matiere.nom}`}
                  />
                </div>
              ),
              className: 'w-12',
            },
          ]
          : []),
        {
          cle: 'matiere',
          entete: t('matieres.title'),
          valeur: (a) => a.matiere.nom,
          cellule: (a) => <span className="font-medium text-navy-900">{a.matiere.nom}</span>,
        },
        {
          cle: 'enseignant',
          entete: t('pedagogie.enseignant'),
          valeur: (a: ClasseMatiere) => a.enseignant?.nom_complet ?? '',
          cellule: (a: ClasseMatiere) => a.enseignant?.nom_complet ?? '—',
        },
        {
          cle: 'coefficient',
          entete: t('pedagogie.coefficient'),
          valeur: (a: ClasseMatiere) => a.coefficient,
          cellule: (a: ClasseMatiere) => a.coefficient,
        },
        {
          cle: 'quota_horaire',
          entete: t('pedagogie.quota_horaire'),
          valeur: (a) => a.quota_horaire ?? 0,
          cellule: (a) => a.quota_horaire ?? '—',
        },
        {
          cle: 'competences',
          entete: 'Compétences évaluées',
          valeur: (a: ClasseMatiere) => a.competences ?? '',
          cellule: (a: ClasseMatiere) => {
            const items = competencesEnLignes(a.competences).split('\n').filter(Boolean)

            if (items.length === 0) {
              return <span className="text-xs text-navy-300">Non renseignées</span>
            }

            return (
              <ul className="max-w-[18rem] list-disc space-y-0.5 pl-4 text-xs text-navy-600">
                {items.map((item) => (
                  <li key={item}>{item}</li>
                ))}
              </ul>
            )
          },
        },
        ...(canAny('affectations.update|affectations.delete')
          ? [
            {
              cle: 'actions',
              entete: t('common.actions'),
              cellule: (a: ClasseMatiere) => (
                <div className="flex items-center gap-1">
                  {can('affectations.update') && (
                    <button
                      onClick={(e) => {
                        e.stopPropagation()
                        setAffectationEnEdition(a)
                      }}
                      className="rounded-lg p-1.5 text-navy-400 hover:bg-cream-100 hover:text-navy-700"
                    >
                      <Pencil className="h-4 w-4" />
                    </button>
                  )}
                  {can('affectations.delete') && (
                    <button
                      onClick={(e) => {
                        e.stopPropagation()
                        retirerAffectation(a.id, a.matiere.nom)
                      }}
                      className="rounded-lg p-1.5 text-navy-400 hover:bg-cream-100 hover:text-red-500"
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  )}
                </div>
              ),
            },
          ]
          : []),
      ]
      : []

  const colonnesCompetences: Colonne<ClasseCompetence>[] = [
    ...(can('competences.attribuer')
      ? [
        {
          cle: 'selection',
          entete: (
            <div className="flex justify-center">
              <input
                type="checkbox"
                checked={(competencesClasse?.length ?? 0) > 0 && competencesSelectionnees.size === competencesClasse?.length}
                onChange={selectionnerToutesCompetences}
                className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                aria-label="Tout sélectionner"
              />
            </div>
          ),
          cellule: (a: ClasseCompetence) => (
            <div className="flex justify-center">
              <input
                type="checkbox"
                checked={competencesSelectionnees.has(a.classe_competence_id)}
                onChange={() => basculerCompetence(a.classe_competence_id)}
                className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                aria-label={`Sélectionner ${a.competence?.label_fr ?? ''}`}
              />
            </div>
          ),
          className: 'w-12',
        },
      ]
      : []),
    {
      cle: 'competence',
      entete: t('competences.singulier'),
      valeur: (a) => a.competence?.label_fr ?? '',
      cellule: (a) => (
        <span className="flex items-center gap-2">
          <span className={clsx('font-medium', a.statut === 'actif' ? 'text-navy-900' : 'text-navy-400')}>
            {a.competence?.label_fr ?? '—'}
          </span>
          {a.statut !== 'actif' && (
            <span className="rounded-full bg-navy-100 px-2 py-0.5 text-[0.625rem] font-semibold uppercase tracking-wide text-navy-500">
              Archivée
            </span>
          )}
        </span>
      ),
    },
    {
      cle: 'matieres',
      entete: t('competences.contenu'),
      valeur: (a) => a.competence?.matieres?.map((m) => m.nom).join(', ') ?? '',
      cellule: (a) =>
        (a.competence?.matieres?.length ?? 0) === 0 ? (
          <span className="text-xs text-gold-600">{t('competences.sans_matiere')}</span>
        ) : (
          <span className="text-navy-600">{a.competence?.matieres?.map((m) => m.nom).join(' · ')}</span>
        ),
      masquerMobile: true,
    },
    {
      // Le titulaire tient par défaut toutes les compétences de sa classe ;
      // la colonne ne se distingue que lorsqu'une compétence a été confiée à
      // quelqu'un d'autre — d'où la mention « titulaire » sur l'héritage.
      cle: 'enseignant',
      entete: t('pedagogie.enseignant'),
      valeur: (a) => a.enseignant?.nom_complet ?? '',
      cellule: (a) =>
        a.enseignant ? (
          <span className="flex flex-col">
            <span className="text-navy-700">{a.enseignant.nom_complet}</span>
            {a.enseignant.herite && <span className="text-xs text-navy-400">Titulaire de la classe</span>}
          </span>
        ) : (
          <span className="text-xs text-gold-600">Sans enseignant</span>
        ),
      masquerMobile: true,
    },
    {
      cle: 'notation',
      entete: t('matieres.notation'),
      valeur: (a) => a.notation ?? 0,
      cellule: (a) => (a.notation ? `/${a.notation}` : t('competences.par_appreciation')),
    },
    {
      cle: 'volets',
      entete: t('matieres.repartition_volets'),
      valeur: (a) => a.volets.length,
      cellule: (a) => (
        <span className="text-xs text-navy-600">
          {a.notation != null
            ? a.volets
              .map((volet) => `${LIBELLES_COMPOSANTES[volet as Composante] ?? volet} /${a.repartition_volets[volet] ?? 0}`)
              .join(' · ')
            : a.volets.map((volet) => LIBELLES_COMPOSANTES[volet as Composante] ?? volet).join(' · ')}
        </span>
      ),
      masquerMobile: true,
    },
    ...(can('competences.attribuer')
      ? [
        {
          cle: 'actions',
          entete: t('common.actions'),
          cellule: (a: ClasseCompetence) => (
            <div className="flex items-center gap-1">
              <button
                onClick={(e) => {
                  e.stopPropagation()
                  setCompetenceEnEdition(a)
                }}
                className="rounded-lg p-1.5 text-navy-400 hover:bg-cream-100 hover:text-navy-700"
              >
                <Pencil className="h-4 w-4" />
              </button>
              <button
                title={a.statut === 'actif' ? 'Archiver' : 'Réactiver'}
                onClick={(e) => {
                  e.stopPropagation()
                  archiverCompetence(a)
                }}
                className="rounded-lg p-1.5 text-navy-400 hover:bg-cream-100 hover:text-navy-700"
              >
                {a.statut === 'actif' ? <Archive className="h-4 w-4" /> : <ArchiveRestore className="h-4 w-4" />}
              </button>
              <button
                onClick={(e) => {
                  e.stopPropagation()
                  retirerCompetence(a)
                }}
                className="rounded-lg p-1.5 text-navy-400 hover:bg-cream-100 hover:text-red-500"
              >
                <Trash2 className="h-4 w-4" />
              </button>
            </div>
          ),
        },
      ]
      : []),
  ]

  if (isLoading || isLoadingCompetences) return <Spinner />

  return (
    <div className="flex flex-col gap-4">
      {canAny('affectations.create|affectations.update|affectations.delete|competences.attribuer|matieres.import') && (
        <div className="flex justify-end gap-2">
          {competencesSelectionnees.size > 0 && !secondaire && can('competences.attribuer') && (
            <>
              <Button size="sm" variant="secondary" onClick={() => setShowCopieCompetences(true)}>
                <Copy className="h-4 w-4" />
                Copier vers une classe ({competencesSelectionnees.size})
              </Button>
              <Button size="sm" variant="danger" onClick={() => setShowSuppressionCompetences(true)}>
                <Trash2 className="h-4 w-4" />
                Supprimer ({competencesSelectionnees.size})
              </Button>
            </>
          )}
          {selectedIds.size > 0 && (
            <>
              {/* Une matière transversale couvre toutes les classes d'un
                  niveau : y reprendre le professeur ligne par ligne est
                  exactement ce que ce bouton évite. */}
              {can('affectations.update') && (
                <Button size="sm" variant="secondary" onClick={() => setEnseignantEnMasse(true)}>
                  <UserCog className="h-4 w-4" />
                  Modifier l'enseignant ({selectedIds.size})
                </Button>
              )}
              {can('affectations.create') && (
                <Button size="sm" variant="secondary" onClick={() => setShowCopyModal(true)}>
                  <Copy className="h-4 w-4" />
                  Copier vers une classe ({selectedIds.size})
                </Button>
              )}
              {can('affectations.delete') && (
                <Button size="sm" variant="danger" onClick={supprimerSelection}>
                  <Trash2 className="h-4 w-4" />
                  Supprimer ({selectedIds.size})
                </Button>
              )}
            </>
          )}
          {/* Au primaire on attribue des compétences, pas des matières : leurs
              matières s'installent d'office. Le formulaire matière par matière
              reste celui du secondaire, où la matière est l'unité notée. */}
          {secondaire ? (
            <Button size="sm" onClick={() => setShowForm((v) => !v)}>
              <Plus className="h-4 w-4" />
              {t('pedagogie.affecter')}
            </Button>
          ) : (
            <Button size="sm" onClick={() => setShowCompetences(true)}>
              <Target className="h-4 w-4" />
              {t('competences.attribuer')}
            </Button>
          )}
          <Button size="sm" variant="secondary" onClick={() => telechargerFichier('/matieres/export', { classe_id: classeId }, 'matieres.xlsx')}>
            <Download className="h-4 w-4" />
            {t('export.excel')}
          </Button>
          {can('matieres.import') && (
            <Button size="sm" variant="secondary" onClick={() => setShowImport(true)}>
              <Upload className="h-4 w-4" />
              Importer une affectation
            </Button>
          )}
        </div>
      )}

      {showForm && secondaire && (
        <form onSubmit={handleSubmit(onSubmit)} className="grid grid-cols-2 gap-3 rounded-xl border border-navy-100 bg-white p-4 sm:grid-cols-4">
          <div className="col-span-2 flex flex-col gap-1.5 sm:col-span-4">
            <div className="relative">
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-navy-300" />
              <Input
                aria-label="Rechercher une matière"
                placeholder="Rechercher une matière…"
                value={rechercheMatiere}
                onChange={(event) => setRechercheMatiere(event.target.value)}
                className="pl-9"
              />
            </div>
            <Select label={t('matieres.title')} {...register('matiere_id', { required: true })}>
              <option value="">—</option>
              {matieresDisponiblesFiltrees.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.nom}
                </option>
              ))}
            </Select>
          </div>
          <Select label={t('pedagogie.enseignant')} {...register('personnel_id')}>
            <option value="">—</option>
            {personnels?.map((p) => (
              <option key={p.id} value={p.id}>
                {p.nom_complet}
              </option>
            ))}
          </Select>
          {secondaire && (
            <Input label={t('pedagogie.coefficient')} type="number" step="0.5" {...register('coefficient', { required: true })} />
          )}
          <Input label={t('pedagogie.quota_horaire')} type="number" {...register('quota_horaire')} />
          {/* Le tronc commun ne se propose qu'après coup (cf. onSubmit) : à la
              création, le groupe n'existe pas encore. On saisit ici les
              compétences de cette classe, le report sur les autres classes du
              cours se fait depuis le crayon de la ligne. */}
          {secondaire && (
            <div className="col-span-2 flex flex-col gap-1.5 sm:col-span-4">
              <Textarea
                label="Compétences évaluées (bulletin)"
                rows={3}
                placeholder={'Compréhension écrite\nProduction écrite'}
                {...register('competences')}
              />
              <p className="text-xs text-navy-400">{AIDE_COMPETENCES}</p>
            </div>
          )}
          <div className="col-span-2 flex items-end gap-2 sm:col-span-4">
            <Button type="submit" size="sm">
              {t('common.save')}
            </Button>
            <Button
              type="button"
              variant="secondary"
              size="sm"
              onClick={() => {
                setShowForm(false)
              }}
            >
              {t('common.cancel')}
            </Button>
          </div>
        </form>
      )}

      {secondaire ? (
        !affectations || affectations.length === 0 ? (
          <EmptyState />
        ) : (
          <DataTable
            colonnes={colonnes}
            lignes={affectations}
            cleLigne={(a) => a.id}
            placeholderRecherche="Rechercher une matière ou un enseignant…"
            messageVide="Aucune affectation pour cette classe."
            parPage={10}
            outils={
              selectedIds.size > 0 && canAny('affectations.create|affectations.delete') ? (
                <div className="flex items-center gap-2">
                  {can('affectations.create') && (
                    <Button variant="secondary" size="sm" onClick={() => setShowCopyModal(true)}>
                      <Copy className="h-4 w-4" />
                      Copier vers une classe ({selectedIds.size})
                    </Button>
                  )}
                  {can('affectations.delete') && (
                    <Button variant="danger" size="sm" onClick={supprimerSelection}>
                      <Trash2 className="h-4 w-4" />
                      Supprimer ({selectedIds.size})
                    </Button>
                  )}
                </div>
              ) : undefined
            }
          />
        )
      ) : !competencesClasse || competencesClasse.length === 0 ? (
        <EmptyState label={t('competences.aucune_dans_classe')} />
      ) : (
        <DataTable
          colonnes={colonnesCompetences}
          lignes={competencesClasse}
          cleLigne={(a) => a.classe_competence_id}
          placeholderRecherche="Rechercher une compétence…"
          messageVide={t('competences.aucune_dans_classe')}
          parPage={10}
        />
      )}

      {enseignantEnMasse && (
        <EnseignantEnMasseModal
          ids={Array.from(selectedIds)}
          onClose={() => setEnseignantEnMasse(false)}
          onDone={() => {
            setEnseignantEnMasse(false)
            setSelectedIds(new Set())
            invalidate()
          }}
        />
      )}

      {showCompetences && (
        <AttribuerCompetencesModal
          classeId={classeId}
          maternelle={ecoleType === 'maternelle'}
          onClose={() => setShowCompetences(false)}
          onAttribuees={() => {
            setShowCompetences(false)
            invalidateCompetences()
          }}
        />
      )}

      {competenceEnEdition && (
        <EditCompetenceModal
          attribution={competenceEnEdition}
          maternelle={ecoleType === 'maternelle'}
          onClose={() => setCompetenceEnEdition(null)}
          onSaved={() => {
            setCompetenceEnEdition(null)
            invalidateCompetences()
            // L'enseignant d'une compétence redescend sur ses matières : la
            // table des affectations du secondaire en dépend aussi.
            invalidate()
          }}
        />
      )}

      {showCopieCompetences && (
        <CopierCompetencesModal
          classeId={classeId}
          attributionIds={[...competencesSelectionnees]}
          onClose={() => setShowCopieCompetences(false)}
          onCopied={() => {
            setShowCopieCompetences(false)
            setCompetencesSelectionnees(new Set())
          }}
        />
      )}

      {showSuppressionCompetences && (
        <SupprimerCompetencesLotModal
          attributions={(competencesClasse ?? []).filter((a) => competencesSelectionnees.has(a.classe_competence_id))}
          onClose={() => setShowSuppressionCompetences(false)}
          onDeleted={() => {
            setShowSuppressionCompetences(false)
            setCompetencesSelectionnees(new Set())
            invalidateCompetences()
            invalidate()
          }}
        />
      )}

      {competenceASupprimerAvecMotDePasse && (
        <SupprimerCompetenceNoteesModal
          attribution={competenceASupprimerAvecMotDePasse}
          onClose={() => setCompetenceASupprimerAvecMotDePasse(null)}
          onDeleted={() => {
            setCompetenceASupprimerAvecMotDePasse(null)
            invalidateCompetences()
          }}
        />
      )}

      {showImport && (
        <ImportModal
          title="Importer les affectations Excel"
          url="/matieres/import"
          columns={['nom', 'enseignant', 'quota_horaire']}
          extraFields={{
            classe_id: classeId,
            cycle: secondaire ? 'secondaire' : 'primaire',
          }}
          onClose={() => setShowImport(false)}
          onImported={() => {
            setShowImport(false)
            invalidate()
          }}
        />
      )}

      {affectationEnEdition && (
        <EditAffectationModal
          affectation={affectationEnEdition}
          classeId={classeId}
          secondaire={secondaire}
          onClose={() => setAffectationEnEdition(null)}
          onSaved={() => {
            setAffectationEnEdition(null)
            invalidate()
          }}
        />
      )}

      {showCopyModal && (
        <CopierVersClasseModal
          classeId={classeId}
          affectationIds={[...selectedIds]}
          onClose={() => setShowCopyModal(false)}
          onCopied={() => {
            setShowCopyModal(false)
            setSelectedIds(new Set())
          }}
        />
      )}

      {propositionsTroncCommun.length > 0 && (
        <TroncCommunApresAffectationModal
          propositions={propositionsTroncCommun}
          onClose={() => setPropositionsTroncCommun([])}
          onDone={() => setPropositionsTroncCommun([])}
        />
      )}
    </div>
  )
}

function EditAffectationModal({
  affectation,
  classeId,
  secondaire,
  onClose,
  onSaved,
}: {
  affectation: ClasseMatiere
  classeId: number
  secondaire: boolean
  onClose: () => void
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const can = useAuthStore((s) => s.can)
  const [serverError, setServerError] = useState<string | null>(null)
  const { data: personnels } = useQuery({
    queryKey: ['personnels', 'all'],
    queryFn: () => fetchPersonnels({ per_page: 100 }),
    enabled: can('affectations.update'),
  })

  // Le cours est-il mutualisé ? Un tronc commun réunit plusieurs classes d'un
  // même niveau devant le même professeur : elles travaillent les mêmes
  // compétences, et les retaper classe par classe n'a aucun sens. La case est
  // cochée d'office — c'est le cas normal ; on peut la décocher pour une
  // classe qui, exceptionnellement, n'a pas traité le même programme.
  const troncCommun = affectation.tronc_commun ?? null
  const autresClasses = (troncCommun?.classes ?? []).filter((c) => c.id !== classeId)
  const [competences, setCompetences] = useState(() => competencesEnLignes(affectation.competences))
  const [propager, setPropager] = useState(autresClasses.length > 0)

  const {
    register,
    handleSubmit,
    formState: { isSubmitting, errors },
  } = useForm<ClasseMatiereUpdatePayload>({
    defaultValues: {
      personnel_id: affectation.enseignant?.id ?? undefined,
      coefficient: affectation.coefficient,
      quota_horaire: affectation.quota_horaire ?? undefined,
    },
  })

  const onSubmit = async (values: ClasseMatiereUpdatePayload) => {
    setServerError(null)
    try {
      await modifierAffectation(affectation.id, {
        personnel_id: values.personnel_id ? Number(values.personnel_id) : null,
        coefficient: secondaire ? Number(values.coefficient) : undefined,
        quota_horaire: values.quota_horaire ? Number(values.quota_horaire) : null,
        competences: competencesEnTexte(competences),
        propager_tronc_commun: propager && autresClasses.length > 0,
      })
      succes('Affectation mise à jour.')
      onSaved()
    } catch (err) {
      setServerError((err as ApiError).message)
    }
  }

  return (
    <Modal title={`Modifier — ${affectation.matiere.nom}`} onClose={onClose}>
      <form onSubmit={handleSubmit(onSubmit)} className="flex flex-col gap-4">
        <Select label={t('pedagogie.enseignant')} error={errors.personnel_id?.message} {...register('personnel_id')}>
          <option value="">—</option>
          {personnels?.map((p) => (
            <option key={p.id} value={p.id}>
              {p.nom_complet}
            </option>
          ))}
        </Select>

        {secondaire && (
          <Input
            label={t('pedagogie.coefficient')}
            type="number"
            step="0.5"
            error={errors.coefficient?.message}
            {...register('coefficient', { required: true })}
          />
        )}

        <Input label={t('pedagogie.quota_horaire')} type="number" {...register('quota_horaire')} />

        <div className="flex flex-col gap-1.5">
          <Textarea
            label="Compétences évaluées (bulletin)"
            rows={4}
            placeholder={'Compréhension écrite\nProduction écrite'}
            value={competences}
            onChange={(e) => setCompetences(e.target.value)}
          />
          <p className="text-xs text-navy-400">{AIDE_COMPETENCES}</p>
        </div>

        {autresClasses.length > 0 && (
          <label className="flex items-start gap-2.5 rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5">
            <input
              type="checkbox"
              checked={propager}
              onChange={(e) => setPropager(e.target.checked)}
              className="mt-0.5 h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
            />
            <span className="flex flex-col gap-0.5 text-sm text-navy-700">
              <span className="flex items-center gap-1.5 font-medium">
                <Users className="h-4 w-4 text-navy-400" />
                Appliquer aux autres classes du tronc commun
              </span>
              <span className="text-xs text-navy-500">
                {troncCommun?.nom} — {autresClasses.map((c) => c.nom).join(', ')}
              </span>
            </span>
          </label>
        )}

        {serverError && <p className="text-sm text-red-500">{serverError}</p>}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" disabled={isSubmitting}>
            {t('common.save')}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

/**
 * Règle une compétence DANS CETTE CLASSE : son barème — notation, volet
 * pratique, répartition des points — et l'enseignant qui en est responsable.
 *
 * L'enseignant est une exception, pas la règle : laissé vide, la compétence
 * revient au titulaire, qui la tient et la saisit. Le désigner confie la
 * compétence à quelqu'un qui n'est pas titulaire de la classe — un intervenant
 * d'anglais ou de sport — qui gagne alors le droit d'en saisir les notes, sans
 * rien retirer au titulaire. Les matières installées par la compétence suivent
 * ce choix côté API.
 */
function EditCompetenceModal({
  attribution,
  maternelle,
  onClose,
  onSaved,
}: {
  attribution: ClasseCompetence
  maternelle?: boolean
  onClose: () => void
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const [serverError, setServerError] = useState<string | null>(null)
  const [bareme, setBareme] = useState<BaremeSaisi>(() => baremeInitial(attribution))
  const [personnelId, setPersonnelId] = useState<number | ''>(attribution.personnel_id ?? '')
  const [envoi, setEnvoi] = useState(false)

  const { data: personnels } = useQuery({
    queryKey: ['personnels', 'competence-responsable'],
    queryFn: () => fetchPersonnels({ per_page: 500 }),
  })

  // Le titulaire s'affiche tel quel dans l'option par défaut : sans son nom,
  // « — » ne dirait pas à qui la compétence revient quand on la rend.
  const titulaire = attribution.enseignant?.herite ? attribution.enseignant.nom_complet : null

  const onSubmit = async (e: FormEvent) => {
    e.preventDefault()
    setServerError(null)
    setEnvoi(true)
    try {
      await modifierAttributionCompetence(attribution.classe_competence_id, {
        ...payloadBareme(bareme, !!maternelle),
        personnel_id: personnelId === '' ? null : Number(personnelId),
      })
      succes(t('competences.attribution_modifiee'))
      onSaved()
    } catch (err) {
      setServerError((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`${t('common.edit')} — ${attribution.competence?.label_fr ?? ''}`} onClose={onClose}>
      <form onSubmit={onSubmit} className="flex flex-col gap-4">
        {maternelle ? (
          <p className="rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-sm text-navy-500">
            {t('competences.par_appreciation')}
          </p>
        ) : (
          <BaremeCompetenceFields valeur={bareme} onChange={setBareme} />
        )}

        <div className="flex flex-col gap-1.5">
          <Select
            label={t('pedagogie.enseignant')}
            value={personnelId}
            onChange={(e) => setPersonnelId(e.target.value === '' ? '' : Number(e.target.value))}
          >
            <option value="">
              {titulaire ? `Titulaire de la classe — ${titulaire}` : 'Titulaire de la classe'}
            </option>
            {personnels?.map((p) => (
              <option key={p.id} value={p.id}>
                {p.nom_complet}
              </option>
            ))}
          </Select>
          <p className="text-xs text-navy-400">
            Par défaut, le titulaire tient la compétence. Désigner quelqu'un d'autre lui confie la compétence dans
            cette classe et lui ouvre la saisie de ses notes.
          </p>
        </div>

        {serverError && <p className="text-sm text-red-500">{serverError}</p>}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" disabled={envoi}>
            {t('common.save')}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

/**
 * Confirmation par mot de passe avant de supprimer une compétence déjà
 * notée : l'API a répondu 409 à une première tentative sans mot de passe
 * (cf. `retirerCompetence`). Cette suppression est destructrice — elle
 * emporte les affectations de matières et toutes les notes saisies pour
 * cette compétence dans la classe — d'où l'étape supplémentaire, sur le
 * même principe qu'un changement de mot de passe ou une action sensible
 * ailleurs dans l'application.
 */
function SupprimerCompetenceNoteesModal({
  attribution,
  onClose,
  onDeleted,
}: {
  attribution: ClasseCompetence
  onClose: () => void
  onDeleted: () => void
}) {
  const [motDePasse, setMotDePasse] = useState('')
  const [serverError, setServerError] = useState<string | null>(null)
  const [envoi, setEnvoi] = useState(false)

  const confirmer = async () => {
    if (!motDePasse) {
      setServerError('Votre mot de passe est requis.')
      return
    }

    setEnvoi(true)
    setServerError(null)

    try {
      await retirerCompetenceClasse(attribution.classe_competence_id, motDePasse)
      succes('Compétence supprimée, avec ses affectations et ses notes.')
      onDeleted()
    } catch (err) {
      setServerError((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Supprimer — ${attribution.competence?.label_fr ?? ''}`} onClose={onClose}>
      <div className="flex flex-col gap-4">
        <p className="text-sm text-navy-600">
          Des notes ont déjà été saisies pour cette compétence dans cette classe. Confirmez votre mot de passe pour la
          supprimer définitivement, avec ses affectations de matières et toutes ses notes — cette action est
          irréversible.
        </p>

        <Input
          type="password"
          label="Votre mot de passe"
          value={motDePasse}
          onChange={(e) => setMotDePasse(e.target.value)}
          autoFocus
          autoComplete="current-password"
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              e.preventDefault()
              void confirmer()
            }
          }}
        />

        {serverError && <p className="text-sm text-red-500">{serverError}</p>}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            Annuler
          </Button>
          <Button type="button" variant="danger" onClick={confirmer} disabled={envoi}>
            {envoi ? 'Suppression…' : 'Supprimer définitivement'}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Retire plusieurs compétences d'une classe d'un coup.
 *
 * L'écran demande d'abord confirmation à sec ; l'API répond 409 si au moins
 * une des compétences du lot porte déjà des notes, et le mot de passe prend
 * alors le relai — même étape que la suppression unitaire, pour la même
 * raison : l'opération emporte les affectations de matières et les notes.
 */
function SupprimerCompetencesLotModal({
  attributions,
  onClose,
  onDeleted,
}: {
  attributions: ClasseCompetence[]
  onClose: () => void
  onDeleted: () => void
}) {
  const [motDePasseRequis, setMotDePasseRequis] = useState(false)
  const [motDePasse, setMotDePasse] = useState('')
  const [serverError, setServerError] = useState<string | null>(null)
  const [envoi, setEnvoi] = useState(false)

  const ids = attributions.map((a) => a.classe_competence_id)

  const supprimer = async () => {
    if (motDePasseRequis && !motDePasse) {
      setServerError('Votre mot de passe est requis.')
      return
    }

    setEnvoi(true)
    setServerError(null)

    try {
      const { retirees } = await batchRetirerCompetencesClasse(ids, motDePasse || undefined)
      succes(`${retirees} compétence(s) retirée(s) de la classe.`)
      onDeleted()
    } catch (err) {
      const apiErr = err as ApiError

      // 409 : des notes existent dans le lot — l'API demande le mot de passe
      // plutôt que de refuser l'opération.
      if (apiErr.status === 409) {
        setMotDePasseRequis(true)
        setServerError(apiErr.message)
        return
      }

      setServerError(apiErr.message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Supprimer ${ids.length} compétence(s)`} onClose={onClose}>
      <div className="flex flex-col gap-4">
        <p className="text-sm text-navy-600">
          Les matières installées par ces compétences dans la classe seront également retirées.
        </p>

        <ul className="max-h-40 overflow-y-auto rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-sm text-navy-600">
          {attributions.map((a) => (
            <li key={a.classe_competence_id}>• {a.competence?.label_fr ?? '—'}</li>
          ))}
        </ul>

        {motDePasseRequis && (
          <Input
            type="password"
            label="Votre mot de passe"
            value={motDePasse}
            onChange={(e) => setMotDePasse(e.target.value)}
            autoFocus
            autoComplete="current-password"
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault()
                void supprimer()
              }
            }}
          />
        )}

        {serverError && <p className="text-sm text-red-500">{serverError}</p>}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            Annuler
          </Button>
          <Button type="button" variant="danger" onClick={supprimer} disabled={envoi}>
            {envoi ? 'Suppression…' : motDePasseRequis ? 'Supprimer définitivement' : 'Supprimer'}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Recopie les compétences sélectionnées vers une ou plusieurs autres classes :
 * le barème réglé une fois sur une section se reporte sur les voisines au lieu
 * d'être ressaisi bloc par bloc. Les matières de chaque compétence s'y
 * installent d'office, comme à l'attribution.
 *
 * Une compétence déjà attribuée dans la classe visée est ignorée, jamais
 * écrasée — on ne défait pas un barème réglé à la main en recopiant un voisin.
 * L'enseignant ne se recopie pas non plus : au primaire, la classe d'arrivée
 * confie ses compétences à son propre titulaire.
 */
function CopierCompetencesModal({
  classeId,
  attributionIds,
  onClose,
  onCopied,
}: {
  classeId: number
  attributionIds: number[]
  onClose: () => void
  onCopied: () => void
}) {
  const { t } = useTranslation()
  const [recherche, setRecherche] = useState('')
  const [cibleIds, setCibleIds] = useState<Set<number>>(new Set())
  const [envoi, setEnvoi] = useState(false)

  const { data: classes, isLoading } = useQuery({
    queryKey: ['classes', 'copier-competences'],
    queryFn: () => fetchClasses(),
  })

  // La classe d'origine n'a rien à faire dans ses propres cibles ; le
  // secondaire non plus, qui n'attribue pas de compétences.
  const classesDisponibles = (classes ?? []).filter((c) => c.id !== classeId && !estSecondaire(c.school?.type))
  const classesFiltrees = recherche
    ? classesDisponibles.filter((c) => c.nom.toLowerCase().includes(recherche.toLowerCase()))
    : classesDisponibles

  const basculerCible = (id: number) =>
    setCibleIds((courant) => {
      const suivant = new Set(courant)
      suivant.has(id) ? suivant.delete(id) : suivant.add(id)
      return suivant
    })

  const copier = async () => {
    if (cibleIds.size === 0) {
      erreur('Choisissez au moins une classe.')
      return
    }

    setEnvoi(true)
    try {
      const { copiees, ignorees } = await copierCompetencesClasse({
        attribution_ids: attributionIds,
        classe_ids: [...cibleIds],
      })
      succes(
        ignorees > 0
          ? `${copiees} compétence(s) copiée(s), ${ignorees} déjà présente(s) ignorée(s).`
          : `${copiees} compétence(s) copiée(s).`,
      )
      onCopied()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Copier vers une classe (${attributionIds.length})`} onClose={onClose}>
      <div className="flex flex-col gap-3">
        <Input
          label="Rechercher une classe"
          value={recherche}
          onChange={(e) => setRecherche(e.target.value)}
          autoFocus
        />

        <p className="rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-xs text-navy-500">
          Le barème et les volets sont repris ; la compétence revient au titulaire de la classe d'arrivée. Une
          compétence déjà attribuée dans la classe visée est laissée telle quelle.
        </p>

        {isLoading ? (
          <Spinner />
        ) : classesFiltrees.length === 0 ? (
          <p className="rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-sm text-navy-400">
            Aucune classe trouvée.
          </p>
        ) : (
          <div className="flex max-h-64 flex-col divide-y divide-navy-50 overflow-y-auto rounded-xl border border-navy-100">
            {classesFiltrees.map((c) => (
              <label key={c.id} className="flex cursor-pointer items-start gap-2.5 px-3 py-2 text-sm hover:bg-cream-50">
                <input
                  type="checkbox"
                  checked={cibleIds.has(c.id)}
                  onChange={() => basculerCible(c.id)}
                  className="mt-0.5 h-4 w-4 flex-none rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                />
                <span className="flex min-w-0 flex-col">
                  <span className="text-navy-800">{c.nom}</span>
                  {c.titulaire ? (
                    <span className="truncate text-xs text-navy-400">Titulaire : {c.titulaire.nom_complet}</span>
                  ) : (
                    <span className="text-xs text-gold-600">Sans titulaire — enseignant laissé vide</span>
                  )}
                </span>
              </label>
            ))}
          </div>
        )}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="button" onClick={copier} disabled={envoi || cibleIds.size === 0}>
            <Copy className="h-4 w-4" />
            {envoi ? '…' : `Copier vers ${cibleIds.size || ''} classe(s)`}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Duplique les affectations sélectionnées vers une ou plusieurs autres
 * classes — le trio matière/enseignant/coefficient n'est plus à ressaisir
 * classe par classe. Une matière déjà affectée dans la classe visée est
 * simplement ignorée, jamais écrasée.
 *
 * L'enseignant fait exception, et l'écran le dit avant qu'on valide : au
 * primaire et en maternelle, c'est le titulaire de la classe d'arrivée qui
 * reprend la matière, pas celui de la classe copiée (cf. `enseignantPour`,
 * côté API). Chaque classe proposée affiche donc l'enseignant qu'elle
 * retiendra réellement.
 */
function CopierVersClasseModal({
  classeId,
  affectationIds,
  onClose,
  onCopied,
}: {
  classeId: number
  affectationIds: number[]
  onClose: () => void
  onCopied: () => void
}) {
  const { t } = useTranslation()
  const [recherche, setRecherche] = useState('')
  const [cibleIds, setCibleIds] = useState<Set<number>>(new Set())
  const [envoi, setEnvoi] = useState(false)

  const { data: classes, isLoading } = useQuery({ queryKey: ['classes', 'copier-affectations'], queryFn: () => fetchClasses() })

  // La classe d'origine n'a rien à faire dans ses propres cibles.
  const classesDisponibles = (classes ?? []).filter((c) => c.id !== classeId)
  const classesFiltrees = recherche
    ? classesDisponibles.filter((c) => c.nom.toLowerCase().includes(recherche.toLowerCase()))
    : classesDisponibles

  // Le titulaire ne s'impose qu'au primaire et en maternelle : au secondaire,
  // la matière suit son professeur spécialiste.
  const suitLeTitulaire = (classe: Classe) => !estSecondaire(classe.school?.type)
  const regleTitulaireVisible = classesDisponibles.some(suitLeTitulaire)

  const basculerCible = (id: number) =>
    setCibleIds((courant) => {
      const suivant = new Set(courant)
      suivant.has(id) ? suivant.delete(id) : suivant.add(id)
      return suivant
    })

  const copier = async () => {
    if (cibleIds.size === 0) {
      erreur('Choisissez au moins une classe.')
      return
    }

    setEnvoi(true)
    try {
      const { copiees, ignorees } = await copierAffectations({
        affectation_ids: affectationIds,
        classe_ids: [...cibleIds],
      })
      succes(
        ignorees > 0
          ? `${copiees} affectation(s) copiée(s), ${ignorees} déjà présente(s) ignorée(s).`
          : `${copiees} affectation(s) copiée(s).`,
      )
      onCopied()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Copier vers une classe (${affectationIds.length})`} onClose={onClose}>
      <div className="flex flex-col gap-3">
        <Input
          label="Rechercher une classe"
          value={recherche}
          onChange={(e) => setRecherche(e.target.value)}
          autoFocus
        />

        {regleTitulaireVisible && (
          <p className="rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-xs text-navy-500">
            Au primaire et en maternelle, la matière copiée revient au titulaire de la classe d'arrivée — pas à
            l'enseignant de la classe copiée.
          </p>
        )}

        {isLoading ? (
          <Spinner />
        ) : classesFiltrees.length === 0 ? (
          <p className="rounded-xl border border-navy-100 bg-cream-50 px-3.5 py-2.5 text-sm text-navy-400">
            Aucune classe trouvée.
          </p>
        ) : (
          <div className="flex max-h-64 flex-col divide-y divide-navy-50 overflow-y-auto rounded-xl border border-navy-100">
            {classesFiltrees.map((c) => (
              <label key={c.id} className="flex cursor-pointer items-start gap-2.5 px-3 py-2 text-sm hover:bg-cream-50">
                <input
                  type="checkbox"
                  checked={cibleIds.has(c.id)}
                  onChange={() => basculerCible(c.id)}
                  className="mt-0.5 h-4 w-4 flex-none rounded border-navy-300 text-gold-600 focus:ring-gold-500"
                />
                <span className="flex min-w-0 flex-col">
                  <span className="text-navy-800">{c.nom}</span>
                  {suitLeTitulaire(c) &&
                    (c.titulaire ? (
                      <span className="truncate text-xs text-navy-400">
                        Enseignant : {c.titulaire.nom_complet}
                      </span>
                    ) : (
                      <span className="text-xs text-gold-600">Sans titulaire — enseignant laissé vide</span>
                    ))}
                </span>
              </label>
            ))}
          </div>
        )}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="button" onClick={copier} disabled={envoi || cibleIds.size === 0}>
            <Copy className="h-4 w-4" />
            {envoi ? '…' : `Copier vers ${cibleIds.size || ''} classe(s)`}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

/**
 * Change l'enseignant de plusieurs affectations d'un coup.
 *
 * « Aucun enseignant » est une option à part entière : c'est le seul moyen de
 * détacher un agent affecté par erreur, ce qu'une liste sans entrée vide
 * rendrait impossible.
 */
function EnseignantEnMasseModal({
  ids,
  onClose,
  onDone,
}: {
  ids: number[]
  onClose: () => void
  onDone: () => void
}) {
  const { t } = useTranslation()
  const [personnelId, setPersonnelId] = useState<number | '' | 'aucun'>('')
  const [envoi, setEnvoi] = useState(false)

  const { data: personnels, isLoading } = useQuery({
    queryKey: ['personnels', 'enseignant-en-masse'],
    queryFn: () => fetchPersonnels({ per_page: 500 }),
  })

  const valider = async () => {
    if (personnelId === '') return

    setEnvoi(true)
    try {
      const { modifiees, ignorees } = await batchEnseignantAffectations(
        ids,
        personnelId === 'aucun' ? null : Number(personnelId),
      )
      succes(
        ignorees > 0
          ? `${modifiees} affectation(s) mise(s) à jour, ${ignorees} ignorée(s) : classe d'une autre école.`
          : `${modifiees} affectation(s) mise(s) à jour.`,
      )
      onDone()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Modifier l'enseignant (${ids.length} affectation(s))`} onClose={onClose}>
      <div className="flex flex-col gap-4">
        {isLoading ? (
          <Spinner />
        ) : (
          <Select
            label={t('pedagogie.enseignant')}
            value={personnelId}
            onChange={(e) => {
              const brut = e.target.value
              setPersonnelId(brut === '' ? '' : brut === 'aucun' ? 'aucun' : Number(brut))
            }}
          >
            <option value="">—</option>
            <option value="aucun">Aucun enseignant (détacher)</option>
            {personnels?.map((personnel) => (
              <option key={personnel.id} value={personnel.id}>
                {personnel.nom_complet}
                {personnel.school ? ` — ${personnel.school.name}` : ''}
              </option>
            ))}
          </Select>
        )}

        <div className="mt-1 flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button disabled={personnelId === '' || envoi} onClick={valider}>
            {t('common.save')}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

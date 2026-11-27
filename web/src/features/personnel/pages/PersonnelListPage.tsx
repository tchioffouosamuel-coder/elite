import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Eye, Pencil, KeyRound, Archive, BriefcaseBusiness, RotateCcw, Trash2, FileSpreadsheet, FileText, FileDown, Upload, Users, Phone, Merge, ClipboardList } from 'lucide-react'
import {
  fetchPersonnels,
  fetchFonctionsReferentiel,
  batchFonctionPersonnel,
  archivePersonnel,
  reactivatePersonnel,
  deletePersonnel,
  batchDeletePersonnel,
  batchArchivePersonnel,
  rattraperTelephonesPersonnel,
  apercuFusionComptesParent,
  fusionnerComptesParent,
  type Personnel,
} from '@/features/personnel/api'
import { telechargerFichier, ouvrirDocument } from '@/shared/lib/download'
import { useAuthStore } from '@/shared/store/authStore'
import { Button } from '@/shared/ui/Button'
import { DataTable, type Colonne } from '@/shared/ui/DataTable'
import { PageHeader } from '@/shared/ui/PageHeader'
import { Badge } from '@/shared/ui/Badge'
import { Spinner, ErrorState } from '@/shared/ui/Feedback'
import { ImportModal } from '@/shared/ui/ImportModal'
import { ActionsMenu } from '@/shared/ui/ActionsMenu'
import { CreateAccountModal } from '@/features/personnel/pages/CreateAccountModal'
import { confirmer, succes, erreur } from '@/shared/lib/alertes'
import { estSecondaire } from '@/shared/lib/ecole'
import { triEcoleSousSystemeNiveauClasse } from '@/shared/lib/triHierarchique'
import type { ApiError } from '@/shared/types/api'
import { fetchSchools } from '@/features/classes/api'
import { Select } from '@/shared/ui/Field'
import { Modal } from '@/shared/ui/Modal'

export function PersonnelListPage() {
  const { t } = useTranslation()
  const can = useAuthStore((s) => s.can)
  const canAny = useAuthStore((s) => s.canAny)
  const user = useAuthStore((s) => s.user)
  const queryClient = useQueryClient()

  const navigate = useNavigate()
  const [showImport, setShowImport] = useState(false)
  const [accountFor, setAccountFor] = useState<number | null>(null)
  const [fonctionEnMasse, setFonctionEnMasse] = useState(false)
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set())
  const [schoolFilter, setSchoolFilter] = useState('')
  const [rattrapageEnCours, setRattrapageEnCours] = useState(false)
  const [fusionEnCours, setFusionEnCours] = useState(false)
  const [ignoresTelephones, setIgnoresTelephones] = useState<Array<{ personnel: string; motif: string }> | null>(null)

  // Recherche, tri et pagination sont pris en charge par DataTable côté client :
  // on charge donc la liste entière plutôt que page par page. À l'échelle d'un
  // établissement (quelques centaines d'agents) la charge reste négligeable.
  const { data, isLoading, isError } = useQuery({
    queryKey: ['personnels'],
    queryFn: () => fetchPersonnels({ per_page: 500 }),
  })
  const { data: schools } = useQuery({ queryKey: ['schools'], queryFn: () => fetchSchools() })

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['personnels'] })

  const secondaire = estSecondaire()
  const personnelsAffiches = data?.filter((personnel) => !schoolFilter || String(personnel.school_id) === schoolFilter) ?? []

  const exporterIdentifiants = async () => {
    const ecoles = user?.is_super_admin ? user.ecoles_accessibles : []

    if (!ecoles || ecoles.length < 2) {
      await ouvrirDocument('/personnels/identifiants')
      return
    }

    for (const ecole of ecoles) {
      await telechargerFichier(
        '/personnels/identifiants',
        undefined,
        `identifiants-${ecole.code || ecole.id}.pdf`,
        { 'X-School-Id': String(ecole.id) },
      )
    }
  }

  /**
   * Réaligne les comptes sur le numéro de leur fiche : ceux ouverts avant que
   * la connexion par téléphone n'existe, dont le numéro n'a jamais été copié,
   * et ceux restés sur un ancien numéro après correction de la fiche. Un seul
   * appel suffit — l'opération ne fait que mettre à jour une colonne sur des
   * comptes déjà créés, pas de découpage en lots à prévoir.
   */
  const rattraperTelephones = async () => {
    const confirme = await confirmer({
      titre: 'Réaligner les téléphones des comptes ?',
      message:
        "Reprend sur chaque compte du personnel le numéro inscrit sur la fiche de l'agent : ceux qui n'en avaient pas encore, et ceux restés sur un ancien numéro après correction — c'est ce qui leur rend la connexion par téléphone.",
      action: 'Rattraper',
      destructif: false,
    })
    if (!confirme) return

    setRattrapageEnCours(true)
    try {
      const { maj, ignores } = await rattraperTelephonesPersonnel()
      succes(
        ignores.length > 0
          ? `${maj} compte(s) réalignés, ${ignores.length} ignoré(s) (numéro manquant ou déjà utilisé).`
          : maj > 0
            ? `${maj} compte(s) réalignés sur le numéro de leur fiche.`
            : 'Aucun compte à réaligner.',
      )
      if (ignores.length > 0) setIgnoresTelephones(ignores)
      invalidate()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setRattrapageEnCours(false)
    }
  }

  /**
   * Fusionne les comptes d'un agent qui est aussi parent d'élève (même
   * téléphone sur sa fiche personnel et sur une fiche tuteur) : ne garde que
   * le compte personnel, avec l'accès parent en plus, et supprime l'autre.
   * Aperçu d'abord — la suppression d'un compte est irréversible.
   */
  const fusionnerParent = async () => {
    setFusionEnCours(true)
    let paires
    try {
      ;({ paires } = await apercuFusionComptesParent())
    } catch (err) {
      erreur((err as ApiError).message)
      setFusionEnCours(false)
      return
    }

    if (paires.length === 0) {
      succes('Aucun doublon personnel/parent détecté.')
      setFusionEnCours(false)
      return
    }

    const apercu = paires
      .slice(0, 8)
      .map((p) => p.personnel)
      .join(', ')
    const reste = paires.length > 8 ? `, et ${paires.length - 8} autre(s)` : ''

    const confirme = await confirmer({
      titre: `Fusionner ${paires.length} compte(s) personnel/parent ?`,
      message: `Ces agents sont aussi parents d'élève, avec deux comptes distincts : ${apercu}${reste}. Leur compte parent sera supprimé et son accès (leurs enfants) rattaché à leur compte personnel — irréversible.`,
      action: 'Fusionner',
    })
    if (!confirme) {
      setFusionEnCours(false)
      return
    }

    try {
      const { fusionnes } = await fusionnerComptesParent()
      succes(`${fusionnes} compte(s) fusionné(s) avec leur compte parent.`)
      invalidate()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setFusionEnCours(false)
    }
  }

  const handleToggleSelect = (id: number) => {
    const newSelected = new Set(selectedIds)
    if (newSelected.has(id)) {
      newSelected.delete(id)
    } else {
      newSelected.add(id)
    }
    setSelectedIds(newSelected)
  }

  const handleSelectAll = (personnels: Personnel[]) => {
    if (selectedIds.size === personnels.length && personnels.length > 0) {
      setSelectedIds(new Set())
    } else {
      setSelectedIds(new Set(personnels.map((p) => p.id)))
    }
  }

  const handleBatchArchive = async () => {
    const ids = Array.from(selectedIds)
    if (ids.length === 0) return

    const confirme = await confirmer({
      titre: `Archiver ${ids.length} membre(s) du personnel ?`,
      message: "Ils n'apparaîtront plus comme actifs. La réactivation reste possible à tout moment.",
      action: 'Archiver',
      destructif: false,
    })
    if (!confirme) return

    try {
      await batchArchivePersonnel(ids)
      setSelectedIds(new Set())
      invalidate()
      succes(`${ids.length} membre(s) du personnel archivé(s).`)
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  const handleBatchDelete = async () => {
    const ids = Array.from(selectedIds)
    if (ids.length === 0) return

    const confirme = await confirmer({
      titre: `Supprimer ${ids.length} membre(s) du personnel ?`,
      message:
        "Cette action est irréversible. Leurs comptes de connexion seront également supprimés ; les affectations (titulaire, professeur principal, matières…) seront simplement libérées.",
      action: 'Supprimer',
    })
    if (!confirme) return

    try {
      const { deleted } = await batchDeletePersonnel(ids)
      setSelectedIds(new Set())
      invalidate()
      succes(`${deleted} membre(s) du personnel supprimé(s).`)
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  const triPersonnels = triEcoleSousSystemeNiveauClasse<Personnel>({
    ecole: (p) => p.school?.name,
  })

  const colonnes: Colonne<Personnel>[] = [
    ...(canAny('personnel.update|personnel.archiver|personnel.delete')
      ? [
        {
          cle: 'selection',
          entete: data ? (
            <input
              type="checkbox"
              checked={selectedIds.size === personnelsAffiches.length && personnelsAffiches.length > 0}
              onClick={(event) => event.stopPropagation()}
              onChange={() => handleSelectAll(personnelsAffiches)}
              className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
            />
          ) : null,
          cellule: (p: Personnel) => (
            <input
              type="checkbox"
              checked={selectedIds.has(p.id)}
              onClick={(event) => event.stopPropagation()}
              onChange={() => handleToggleSelect(p.id)}
              className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
            />
          ),
        } satisfies Colonne<Personnel>,
      ]
      : []),
    {
      cle: 'nom',
      entete: t('personnel.nom_complet'),
      valeur: (p) => p.nom_complet,
      cellule: (p) => <span className="font-semibold text-navy-900">{p.nom_complet}</span>,
    },
    { cle: 'fonction', entete: t('personnel.fonction'), valeur: (p) => p.fonction, cellule: (p) => p.fonction },
    {
      cle: 'school',
      entete: t('classes.ecole'),
      valeur: (p) => p.school?.name,
      cellule: (p) => <span className="text-navy-600">{p.school?.name ?? '—'}</span>,
      masquerMobile: true,
    },
    // Les départements n'existent qu'au secondaire : ailleurs la colonne
    // n'afficherait qu'une suite de tirets.
    ...(secondaire
      ? [
        {
          cle: 'departement',
          entete: t('personnel.departement'),
          valeur: (p: Personnel) => p.departement?.nom,
          cellule: (p: Personnel) => p.departement?.nom ?? '—',
          masquerMobile: true,
        },
      ]
      : []),
    {
      cle: 'telephone',
      entete: t('personnel.telephone'),
      valeur: (p) => p.telephone,
      cellule: (p) => p.telephone ?? '—',
      masquerMobile: true,
    },
    {
      cle: 'statut',
      entete: t('personnel.statut'),
      valeur: (p) => p.statut,
      cellule: (p) => <Badge tone={p.statut === 'actif' ? 'green' : 'neutral'}>{t(`personnel.${p.statut}`)}</Badge>,
    },
    {
      cle: 'actions',
      entete: t('common.actions'),
      cellule: (p) => (
        <div className="flex items-center gap-1">
          <button
            title={t('common.view')}
            onClick={(event) => {
              event.stopPropagation()
              navigate(`/personnel/${p.id}`)
            }}
            className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700"
          >
            <Eye className="h-4 w-4" />
          </button>
          {can('personnel.update') && (
            <button
              title={t('common.edit')}
              onClick={(event) => {
                event.stopPropagation()
                navigate(`/personnel/${p.id}/edit`)
              }}
              className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700"
            >
              <Pencil className="h-4 w-4" />
            </button>
          )}
          {can('personnel.comptes') && !p.a_un_compte && (
            <button
              title={t('personnel.create_account')}
              onClick={(event) => {
                event.stopPropagation()
                setAccountFor(p.id)
              }}
              className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700"
            >
              <KeyRound className="h-4 w-4" />
            </button>
          )}
          {can('personnel.archiver') &&
            (p.statut === 'actif' ? (
              <button
                title={t('common.archive')}
                onClick={async (event) => {
                  event.stopPropagation()
                  const confirme = await confirmer({
                    titre: `Archiver ${p.nom_complet} ?`,
                    message:
                      "Le compte n'apparaîtra plus dans les listes actives. L'historique est conservé et la réactivation reste possible.",
                    action: 'Archiver',
                  })
                  if (!confirme) return
                  await archivePersonnel(p.id)
                  invalidate()
                  succes('Personnel archivé.')
                }}
                className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-red-500"
              >
                <Archive className="h-4 w-4" />
              </button>
            ) : (
              <button
                title={t('common.reactivate')}
                onClick={async (event) => {
                  event.stopPropagation()
                  await reactivatePersonnel(p.id)
                  invalidate()
                  succes('Personnel réactivé.')
                }}
                className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-green-600"
              >
                <RotateCcw className="h-4 w-4" />
              </button>
            ))}
          {can('personnel.delete') && (
            <button
              title={t('common.delete')}
              onClick={async (event) => {
                event.stopPropagation()
                const confirme = await confirmer({
                  titre: `Supprimer ${p.nom_complet} ?`,
                  message:
                    "Cette action est irréversible. Son compte de connexion sera également supprimé ; les affectations (titulaire, professeur principal, matières…) seront simplement libérées.",
                  action: 'Supprimer',
                })
                if (!confirme) return
                try {
                  await deletePersonnel(p.id)
                  invalidate()
                  succes('Membre du personnel supprimé.')
                } catch (err) {
                  erreur((err as ApiError).message)
                }
              }}
              className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-red-600"
            >
              <Trash2 className="h-4 w-4" />
            </button>
          )}
        </div>
      ),
    },
  ]

  return (
    <div className="flex flex-col gap-5">
      <PageHeader
        titre={t('personnel.title')}
        icon={Users}
        actions={
          <>
            {/* Un seul menu « Actions » range les exports, l'import et les
                opérations de maintenance par section, plutôt que d'aligner
                sept boutons qui débordaient sur deux lignes. Seul « Ajouter »
                reste hors menu, comme action principale de la page. */}
            <ActionsMenu
              label={t('common.actions')}
              variant="secondary"
              groupes={[
                {
                  titre: 'Documents',
                  items: [
                    { label: t('personnel.fichier'), icon: FileText, onClick: () => ouvrirDocument('/personnels/fichier') },
                    {
                      label: 'Liste personnalisée enseignants',
                      icon: ClipboardList,
                      onClick: () => navigate('/personnel/liste-personnalisee'),
                    },
                    {
                      label: t('export.excel'),
                      icon: FileSpreadsheet,
                      onClick: () => telechargerFichier('/personnels/export', undefined, 'personnel.xlsx'),
                    },
                    {
                      label: t('import.telecharger_modele'),
                      icon: FileDown,
                      onClick: () => telechargerFichier('/personnels/modele', undefined, 'modele-personnel.xlsx'),
                    },
                    can('personnel.comptes') && {
                      label: user?.is_super_admin && (user.ecoles_accessibles?.length ?? 0) >= 2
                        ? `${t('personnel.identifiants')} (${user.ecoles_accessibles.length} PDF)`
                        : t('personnel.identifiants'),
                      icon: KeyRound,
                      onClick: exporterIdentifiants,
                    },
                  ],
                },
                {
                  titre: 'Import',
                  items: [
                    can('personnel.import') && {
                      label: t('personnel.import'),
                      icon: Upload,
                      onClick: () => setShowImport(true),
                    },
                  ],
                },
                {
                  titre: 'Maintenance',
                  items: [
                    can('personnel.update') && {
                      label: 'Réaligner les téléphones des comptes',
                      aide: "Reprend sur chaque compte le numéro de la fiche de l'agent",
                      icon: Phone,
                      disabled: rattrapageEnCours,
                      onClick: rattraperTelephones,
                    },
                    can('personnel.comptes') && {
                      label: 'Fusionner comptes parent',
                      aide: 'Fusionne les comptes personnel/parent en doublon',
                      icon: Merge,
                      disabled: fusionEnCours,
                      onClick: fusionnerParent,
                    },
                  ],
                },
              ]}
            />

            {can('personnel.create') && (
              <Button onClick={() => navigate('/personnel/nouveau')}>
                <Plus className="h-4 w-4" />
                {t('personnel.add')}
              </Button>
            )}
          </>
        }
      />

      {selectedIds.size > 0 && canAny('personnel.update|personnel.archiver|personnel.delete') && (
        <div className="rounded-lg border border-blue-200 bg-blue-50 p-4">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <p className="font-medium text-navy-900">{selectedIds.size} membre(s) du personnel sélectionné(s)</p>
            <div className="flex flex-wrap gap-2">
              {/* La fonction porte les privilèges : après un import, des dizaines
                  d'agents arrivent sans, et les doter un par un est la corvée
                  que ce bouton supprime. */}
              {can('personnel.update') && (
                <Button variant="secondary" onClick={() => setFonctionEnMasse(true)}>
                  <BriefcaseBusiness className="h-4 w-4" />
                  Modifier la fonction
                </Button>
              )}
              {can('personnel.archiver') && (
                <Button variant="secondary" onClick={handleBatchArchive}>
                  <Archive className="h-4 w-4" />
                  Archiver
                </Button>
              )}
              {can('personnel.delete') && (
                <Button variant="danger" onClick={handleBatchDelete}>
                  <Trash2 className="h-4 w-4" />
                  Supprimer
                </Button>
              )}
              <button
                onClick={() => setSelectedIds(new Set())}
                className="rounded-lg px-4 py-2 text-sm font-medium text-navy-600 hover:bg-navy-50 whitespace-nowrap"
              >
                Annuler
              </button>
            </div>
          </div>
        </div>
      )}

      {isLoading ? (
        <Spinner />
      ) : isError || !data ? (
        <ErrorState />
      ) : (
        <DataTable
          colonnes={colonnes}
          lignes={personnelsAffiches}
          cleLigne={(p) => p.id}
          onLigneClick={(p) => navigate(`/personnel/${p.id}`)}
          placeholderRecherche={t('personnel.search_placeholder')}
          messageVide={t('personnel.empty')}
          largeurMin={760}
          triDefaut={triPersonnels}
          outils={
            <Select value={schoolFilter} onChange={(event) => setSchoolFilter(event.target.value)}>
              <option value="">Toutes les écoles</option>
              {schools?.map((school) => (
                <option key={school.id} value={school.id}>
                  {school.name}
                </option>
              ))}
            </Select>
          }
        />
      )}

      {fonctionEnMasse && (
        <FonctionEnMasseModal
          ids={Array.from(selectedIds)}
          onClose={() => setFonctionEnMasse(false)}
          onDone={() => {
            setFonctionEnMasse(false)
            setSelectedIds(new Set())
            invalidate()
          }}
        />
      )}

      {accountFor && (
        <CreateAccountModal
          personnelId={accountFor}
          onClose={() => setAccountFor(null)}
          onCreated={() => {
            setAccountFor(null)
            invalidate()
          }}
        />
      )}
      {showImport && (
        <ImportModal
          title={t('personnel.import')}
          url="/personnels/import"
          columns={[
            'Teachers name / NOMS DES ENSEIGNANTS',
            'Civilité (Mr/Mrs/Mlle)',
            'Matricules',
            'Numéro unique (CNI)',
            'N°CNPS',
            'Births',
            'Date Start',
            'Date end',
            'Date retraite',
            'Division of Origine',
            'Residence',
            'ORANGE',
            'MTN',
            'Married?',
            'NB children <21yrs',
            'Diplôme Prof',
            'Diplôme Academic',
            'Affectations / Duty post',
            'Département',
            'N° Permis',
            'Type contrat (CDI/CDD)',
            'Statut contrat (Essai/Permanent/Vacataire)',
            'Catégorie/Échelon',
            'Grade MINEDUB',
            'Absent depuis',
            'Motif absence',
            'Dossier disciplinaire (Oui/Non)',
            'Date décès',
            'Banque',
            'N° Compte',
            'Nom du père',
            'Statut père (Vivant/Décédé)',
            'Téléphone père',
            'Nom de la mère',
            'Statut mère (Vivant/Décédé)',
            'Téléphone mère',
          ]}
          onClose={() => setShowImport(false)}
          onImported={invalidate}
        />
      )}

      {ignoresTelephones && (
        <Modal title={`${ignoresTelephones.length} compte(s) ignoré(s)`} onClose={() => setIgnoresTelephones(null)}>
          <ul className="divide-y divide-navy-50">
            {ignoresTelephones.map((i, index) => (
              <li key={index} className="flex flex-col gap-0.5 py-2.5">
                <span className="font-medium text-navy-900">{i.personnel}</span>
                <span className="text-sm text-navy-500">{i.motif}</span>
              </li>
            ))}
          </ul>
        </Modal>
      )}
    </div>
  )
}

/**
 * Change la fonction de plusieurs agents d'un coup.
 *
 * Le référentiel est propre à chaque école : une sélection qui couvre
 * plusieurs établissements verra les agents des autres écoles ignorés, ce que
 * l'API remonte et que l'on répète ici plutôt que de le laisser deviner.
 */
function FonctionEnMasseModal({
  ids,
  onClose,
  onDone,
}: {
  ids: number[]
  onClose: () => void
  onDone: () => void
}) {
  const { t } = useTranslation()
  const [fonctionId, setFonctionId] = useState<number | ''>('')
  const [envoi, setEnvoi] = useState(false)

  const { data: fonctions, isLoading } = useQuery({
    queryKey: ['fonctions-referentiel'],
    queryFn: fetchFonctionsReferentiel,
  })

  const valider = async () => {
    if (fonctionId === '') return

    setEnvoi(true)
    try {
      const { modifies, ignores } = await batchFonctionPersonnel(ids, Number(fonctionId))
      succes(
        ignores > 0
          ? `${modifies} agent(s) mis à jour, ${ignores} ignoré(s) : fonction d'une autre école.`
          : `${modifies} agent(s) mis à jour.`,
      )
      onDone()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Modal title={`Modifier la fonction (${ids.length} agent(s))`} onClose={onClose}>
      <div className="flex flex-col gap-4">
        {isLoading ? (
          <Spinner />
        ) : (
          <Select
            label={t('personnel.fonction')}
            value={fonctionId}
            onChange={(e) => setFonctionId(e.target.value ? Number(e.target.value) : '')}
          >
            <option value="">—</option>
            {fonctions?.map((fonction) => (
              <option key={fonction.id} value={fonction.id}>
                {fonction.label}
                {fonction.school ? ` — ${fonction.school.name}` : ''}
              </option>
            ))}
          </Select>
        )}

        <p className="rounded-xl bg-cream-100 px-3.5 py-2.5 text-xs text-navy-500">
          La fonction porte les privilèges de l'agent : ce changement ouvre ou retire des accès.
        </p>

        <div className="mt-1 flex justify-end gap-2">
          <Button variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button disabled={fonctionId === '' || envoi} onClick={valider}>
            {t('common.save')}
          </Button>
        </div>
      </div>
    </Modal>
  )
}

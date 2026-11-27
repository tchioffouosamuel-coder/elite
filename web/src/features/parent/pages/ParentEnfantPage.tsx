import { useState } from 'react'
import { useParams, Link, useNavigate } from 'react-router-dom'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { useTranslation } from 'react-i18next'
import type { TFunction } from 'i18next'
import { JOURS } from '@/features/emploiDuTemps/api'
import {
  ArrowLeft,
  FileDown,
  Wallet,
  HeartPulse,
  UserRound,
  GitBranch,
  CalendarX,
  MessageSquare,
  ShieldCheck,
  ShieldAlert,
  Send,
  FilePlus2,
  Pencil,
  Clock,
  CalendarClock,
  Stethoscope,
  Gavel,
  FileEdit,
  ChevronRight,
  Check,
  TrendingUp,
  Camera,
  Lock,
} from 'lucide-react'
import {
  fetchEnfant,
  fetchFinanceEnfant,
  fetchLeconsSemaineEnfant,
  fetchAbsencesEnfant,
  fetchAssiduiteEnfant,
  fetchJustificationsEnfant,
  soumettreJustification,
  fetchObservationsEnfant,
  soumettreObservation,
  fetchHistoriqueModifications,
  soumettreModification,
  fetchEmploiDuTempsEnfant,
  emploiDuTempsPdfEnfantUrl,
  fetchVisitesInfirmerieEnfant,
  fetchSanctionsEnfant,
  completerPhotoEnfant,
  fetchNotesSequenceEnfant,
  type MotifJustification,
  type LeconsSemaine,
  type JourAssiduite,
  type EnfantDossier,
  type ModificationEnfantPayload,
  type SequenceNotesEnfant,
  type TendanceNote,
  type VoletNotesEnfant,
} from '@/features/parent/api'
import { PhotoCaptureModal } from '@/features/parent/components/PhotoCaptureModal'
import { PaymentProgress } from '@/features/parent/components/PaymentProgress'
import { paymentDaysRemaining, usePaymentDay } from '@/features/parent/components/usePaymentDay'
import { Photo } from '@/features/eleves/components/Photo'
import { francs } from '@/features/finance/api'
import type { Echeancier as EcheancierType, StatutTranche } from '@/features/finance/api'
import { ouvrirDocument } from '@/shared/lib/download'
import { Card } from '@/shared/ui/Card'
import { Button } from '@/shared/ui/Button'
import { Badge } from '@/shared/ui/Badge'
import { Modal } from '@/shared/ui/Modal'
import { Input, Select, Textarea } from '@/shared/ui/Field'
import { Spinner, ErrorState } from '@/shared/ui/Feedback'
import { erreur, succes } from '@/shared/lib/alertes'
import type { ApiError } from '@/shared/types/api'

const MOTIFS_JUSTIFICATION: { valeur: MotifJustification; libelle: string }[] = [
  { valeur: 'maladie', libelle: 'Maladie / Illness' },
  { valeur: 'scolarite', libelle: "Raison d'ordre scolaire / School-related reason" },
  { valeur: 'permission', libelle: 'Permission / Leave' },
]

const STATUT_MODIFICATION_TONE = { en_attente: 'gold', validee: 'green', rejetee: 'red' } as const
const STATUT_MODIFICATION_LABEL = {
  en_attente: 'En attente / Pending',
  validee: 'Validée / Approved',
  rejetee: 'Rejetée / Rejected',
} as const

function Champ({ label, valeur }: { label: string; valeur: string | null | undefined }) {
  return (
    <div className="flex flex-col gap-0.5">
      <span className="text-xs font-semibold uppercase tracking-wide text-navy-400">{label}</span>
      <span className="text-sm font-medium text-navy-800">{valeur || '—'}</span>
    </div>
  )
}

/**
 * Tout ce qui concerne un enfant, sur un seul écran — pas d'onglets : le
 * parent doit pouvoir tout voir en défilant, sans naviguer d'écran en écran.
 */
export function ParentEnfantPage() {
  const { t } = useTranslation()
  const { id } = useParams<{ id: string }>()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const eleveId = Number(id)
  const [modificationOuverte, setModificationOuverte] = useState(false)
  const [captureOuverte, setCaptureOuverte] = useState(false)

  const ajouterPhoto = async (fichier: File) => {
    try {
      await completerPhotoEnfant(eleveId, fichier)
      succes('Photo ajoutée. / Photo added.')
      setCaptureOuverte(false)
      queryClient.invalidateQueries({ queryKey: ['parent-enfant', eleveId] })
      queryClient.invalidateQueries({ queryKey: ['parent-enfants'] })
      queryClient.invalidateQueries({ queryKey: ['parent-champs-manquants'] })
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  const { data: e, isLoading, isError } = useQuery({ queryKey: ['parent-enfant', eleveId], queryFn: () => fetchEnfant(eleveId) })
  // Un seul appel pour le bandeau "en attente" et l'historique complet : la
  // demande en attente, s'il y en a une, est simplement la première de
  // l'historique (déjà trié du plus récent au plus ancien côté API).
  const { data: historiqueModifications } = useQuery({
    queryKey: ['parent-modifications', eleveId],
    queryFn: () => fetchHistoriqueModifications(eleveId),
  })
  const modificationEnAttente = historiqueModifications?.find((m) => m.statut === 'en_attente')
  const proposerPhoto = async (file: File) => {
    await soumettreModification(eleveId, {}, file)
    await queryClient.invalidateQueries({ queryKey: ['parent-modifications', eleveId] })
    succes(t('photos.request_sent'))
  }

  if (isLoading) return <Spinner />
  if (isError || !e) return <ErrorState />

  return (
    <div className="flex flex-col gap-5">
      <div>
        <Link to="/parent" className="mb-2 flex w-fit items-center gap-1.5 text-sm font-medium text-navy-500 hover:text-navy-700">
          <ArrowLeft className="h-4 w-4" />
          Mes enfants / My children
        </Link>
        <div className="flex flex-wrap items-center gap-3">
          {e.photo_url ? (
            <Photo url={e.photo_url} nom={e.nom_complet} onReplace={proposerPhoto}><img src={e.photo_url} alt={e.nom_complet} className="h-14 w-14 rounded-full object-cover ring-1 ring-navy-100" /></Photo>
          ) : e.photo_modifiable ? (
            <button
              type="button"
              onClick={() => setCaptureOuverte(true)}
              title="Ajouter une photo / Add a photo"
              className="group relative flex h-14 w-14 items-center justify-center rounded-full bg-navy-700 text-lg font-bold text-cream-50 transition-colors hover:bg-navy-600"
            >
              <span className="group-hover:opacity-0">{e.nom_complet.split(' ').map((p) => p[0]).slice(0, 2).join('').toUpperCase()}</span>
              <Camera className="absolute h-5 w-5 opacity-0 transition-opacity group-hover:opacity-100" />
            </button>
          ) : (
            <div className="flex h-14 w-14 items-center justify-center rounded-full bg-navy-700 text-lg font-bold text-cream-50">
              {e.nom_complet.split(' ').map((p) => p[0]).slice(0, 2).join('').toUpperCase()}
            </div>
          )}
          <div className="min-w-0">
            <h1 className="break-words font-display text-2xl font-bold tracking-tight text-navy-900">{e.nom_complet}</h1>
            <p className="break-words text-sm text-navy-400">{[e.matricule, e.classe?.nom, e.school?.name].filter(Boolean).join(' · ') || '—'}</p>
          </div>
          <div className="flex w-full flex-wrap items-center gap-2 sm:ml-auto sm:w-auto">
            {e.sante.aptitude === 'inapte' && <Badge tone="red">Inapte au sport / Unfit for sports</Badge>}
            {modificationEnAttente ? (
              <Badge tone="gold">
                <Clock className="h-3 w-3" />
                Modification en attente / Edit pending
              </Badge>
            ) : (
              <Button className="flex-1 sm:flex-none" variant="secondary" onClick={() => setModificationOuverte(true)}>
                <Pencil className="h-4 w-4" />
                Modifier mes informations / Edit my information
              </Button>
            )}
            <Button className="flex-1 sm:flex-none" onClick={() => navigate(`/parent/preinscription/existant/${eleveId}`)}>
              <FilePlus2 className="h-4 w-4" />
              Préinscription / Pre-registration
            </Button>
          </div>
        </div>
      </div>

      {modificationEnAttente && (
        <p className="flex items-center gap-2 rounded-xl bg-gold-50 px-3.5 py-2.5 text-sm text-gold-800">
          <Clock className="h-4 w-4 flex-none" />
          Une modification de fiche est en attente de validation par l'établissement, déposée le / A profile edit is
          awaiting the school's approval, submitted on{' '}
          {new Date(modificationEnAttente.created_at).toLocaleString('fr-FR')}.
        </p>
      )}

      <Card>
        <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
          <UserRound className="h-4 w-4" />
          Identité / Identity
        </h2>
        <div className="mb-4 flex items-center gap-4">
          {e.photo_url ? (
            <Photo url={e.photo_url} nom={e.nom_complet} onReplace={proposerPhoto}><img src={e.photo_url} alt={e.nom_complet} className="h-24 w-24 flex-none rounded-xl object-cover ring-1 ring-navy-100" /></Photo>
          ) : e.photo_modifiable ? (
            <button
              type="button"
              onClick={() => setCaptureOuverte(true)}
              title="Ajouter une photo / Add a photo"
              className="group flex h-24 w-24 flex-none flex-col items-center justify-center gap-1 rounded-xl bg-cream-100 text-navy-300 ring-1 ring-navy-100 transition-colors hover:bg-cream-200 hover:text-navy-500"
            >
              <Camera className="h-5 w-5" />
              <span className="px-1 text-center text-[0.6875rem] font-medium leading-tight">Ajouter une photo / Add a photo</span>
            </button>
          ) : (
            // L'école photographie elle-même ses élèves : on le dit, plutôt
            // que de laisser un emplacement vide qui ressemble à une panne.
            <div
              className="flex h-24 w-24 flex-none flex-col items-center justify-center gap-1 rounded-xl bg-cream-100 text-navy-300 ring-1 ring-navy-100"
              title="Photo prise par l'école / Photo taken by the school"
            >
              <Camera className="h-5 w-5" />
              <span className="px-1 text-center text-[0.6875rem] font-medium leading-tight">
                Photo prise par l'école / Taken by the school
              </span>
            </div>
          )}
          <Champ label="Nom complet / Full name" valeur={e.nom_complet} />
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <Champ label="Sexe / Sex" valeur={e.sexe === 'F' ? 'Féminin / Female' : 'Masculin / Male'} />
          <Champ label="Date de naissance / Date of birth" valeur={e.date_naissance} />
          <Champ label="Lieu de naissance / Place of birth" valeur={e.lieu_naissance} />
          <Champ label="Adresse / Address" valeur={e.adresse} />
          <Champ label="N° acte de naissance / Birth certificate no." valeur={e.acte_naissance.numero} />
          <Champ label="Lieu de délivrance / Place of issue" valeur={e.acte_naissance.lieu_delivrance} />
          <Champ label="Officier d'état civil / Registrar" valeur={e.acte_naissance.officier_etat_civil} />
        </div>
      </Card>

      <Card>
        <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
          <HeartPulse className="h-4 w-4 text-gold-500" />
          Situation sanitaire / Health situation
        </h2>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Champ label="Groupe sanguin / Blood type" valeur={e.sante.groupe_sanguin} />
          <Champ label="Aptitude / Fitness" valeur={e.sante.aptitude === 'apte' ? 'Apte / Fit' : 'Inapte / Unfit'} />
          <div className="sm:col-span-2 lg:col-span-2">
            <Champ label="Allergies" valeur={e.sante.allergies} />
          </div>
          <div className="sm:col-span-2 lg:col-span-4">
            <Champ label="Situation sanitaire / Health situation" valeur={e.sante.situation_sanitaire} />
          </div>
        </div>
      </Card>

      <Card>
        <h2 className="mb-4 text-sm font-bold uppercase tracking-wide text-navy-500">Tuteurs / Guardians</h2>
        <div className="flex flex-col divide-y divide-navy-100">
          {e.tuteurs.map((t) => (
            <div key={t.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
              <div>
                <p className="text-sm font-semibold text-navy-800">
                  {t.nom_complet}
                  {t.is_principal && <span className="ml-2 text-xs font-medium text-gold-600">Principal / Primary</span>}
                </p>
                <p className="text-xs text-navy-400">{t.lien_parente || '—'}</p>
              </div>
              <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-navy-500">
                {t.telephone && <span>{t.telephone}</span>}
                {t.email && <span>{t.email}</span>}
                {t.lieu_service && <span>{t.lieu_service}</span>}
              </div>
            </div>
          ))}
        </div>
      </Card>

      <FinanceCard eleveId={eleveId} />
      <NotesCard eleveId={eleveId} />
      <LeconsSemaineCard eleveId={eleveId} />
      <EmploiDuTempsCard eleveId={eleveId} />
      <TauxAssiduiteCard eleveId={eleveId} />
      <AssiduiteCard eleveId={eleveId} />
      <InfirmerieCard eleveId={eleveId} />
      <DisciplineCard eleveId={eleveId} />
      <ObservationsCard eleveId={eleveId} />

      {historiqueModifications && historiqueModifications.length > 0 && (
        <Card>
          <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
            <FileEdit className="h-4 w-4" />
            Mes demandes de modification / My edit requests
          </h2>
          <div className="flex flex-col divide-y divide-navy-50">
            {historiqueModifications.map((m) => (
              <div key={m.id} className="flex flex-col gap-1.5 py-2.5 first:pt-0 last:pb-0">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-sm text-navy-700">
                    Déposée le / Submitted on {new Date(m.created_at).toLocaleString('fr-FR')}
                  </span>
                  <Badge tone={STATUT_MODIFICATION_TONE[m.statut]}>{STATUT_MODIFICATION_LABEL[m.statut]}</Badge>
                </div>
                {m.statut === 'rejetee' && m.motif_rejet && (
                  <p className="rounded-lg bg-red-50 px-2.5 py-1.5 text-xs text-red-700">{m.motif_rejet}</p>
                )}
                {m.statut === 'validee' && (
                  <p className="text-xs text-green-700">Appliquée à la fiche de l'enfant. / Applied to the child's profile.</p>
                )}
              </div>
            ))}
          </div>
        </Card>
      )}

      {modificationOuverte && (
        <ModifierInfosModal
          eleveId={eleveId}
          enfant={e}
          onClose={() => setModificationOuverte(false)}
          onSubmitted={() => {
            queryClient.invalidateQueries({ queryKey: ['parent-modifications', eleveId] })
            setModificationOuverte(false)
          }}
        />
      )}

      {captureOuverte && (
        <PhotoCaptureModal
          titre={`Photo de ${e.nom_complet} / ${e.nom_complet}'s photo`}
          onClose={() => setCaptureOuverte(false)}
          onValider={ajouterPhoto}
        />
      )}
    </div>
  )
}

function ModifierInfosModal({
  eleveId,
  enfant,
  onClose,
  onSubmitted,
}: {
  eleveId: number
  enfant: EnfantDossier
  onClose: () => void
  onSubmitted: () => void
}) {
  const {
    register,
    handleSubmit,
    formState: { isSubmitting, errors },
  } = useForm<{
    nom_complet: string
    sexe: 'M' | 'F'
    date_naissance: string
    lieu_naissance: string
    adresse: string
    numero_acte_naissance: string
    lieu_delivrance_acte: string
    officier_etat_civil: string
    groupe_sanguin: string
    aptitude: 'apte' | 'inapte'
    allergies: string
    situation_sanitaire: string
  }>({
    defaultValues: {
      nom_complet: enfant.nom_complet,
      sexe: enfant.sexe,
      date_naissance: enfant.date_naissance ?? '',
      lieu_naissance: enfant.lieu_naissance ?? '',
      adresse: enfant.adresse ?? '',
      numero_acte_naissance: enfant.acte_naissance.numero ?? '',
      lieu_delivrance_acte: enfant.acte_naissance.lieu_delivrance ?? '',
      officier_etat_civil: enfant.acte_naissance.officier_etat_civil ?? '',
      groupe_sanguin: enfant.sante.groupe_sanguin ?? '',
      aptitude: enfant.sante.aptitude,
      allergies: enfant.sante.allergies ?? '',
      situation_sanitaire: enfant.sante.situation_sanitaire ?? '',
    },
  })

  const onSubmit = async (values: ModificationEnfantPayload) => {
    try {
      await soumettreModification(eleveId, values)
      succes("Modification transmise, en attente de validation par l'établissement. / Edit submitted, awaiting school approval.")
      onSubmitted()
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  return (
    <Modal title="Modifier mes informations / Edit my information" onClose={onClose}>
      <form onSubmit={handleSubmit(onSubmit)} className="flex flex-col gap-4">
        <p className="rounded-lg bg-cream-100 px-3 py-2 text-xs text-navy-500">
          Ces modifications seront examinées par l'établissement avant d'être appliquées à la fiche de l'enfant. / These
          changes will be reviewed by the school before being applied to the child's profile.
        </p>

        <h3 className="text-sm font-bold uppercase tracking-wide text-navy-500">Identité / Identity</h3>
        <Input
          label="Nom complet / Full name"
          error={errors.nom_complet?.message}
          {...register('nom_complet', { required: 'Requis. / Required.' })}
        />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Select label="Sexe / Sex" error={errors.sexe?.message} {...register('sexe', { required: 'Requis. / Required.' })}>
            <option value="F">Féminin / Female</option>
            <option value="M">Masculin / Male</option>
          </Select>
          <Input
            label="Date de naissance / Date of birth"
            type="date"
            error={errors.date_naissance?.message}
            {...register('date_naissance', { required: 'Requis. / Required.' })}
          />
        </div>
        <Input label="Lieu de naissance / Place of birth" {...register('lieu_naissance')} />
        <Input label="Adresse / Address" {...register('adresse')} />
        <Input label="N° acte de naissance / Birth certificate no." {...register('numero_acte_naissance')} />
        <Input label="Lieu de délivrance / Place of issue" {...register('lieu_delivrance_acte')} />
        <Input label="Nom de l'officier d'état civil / Registrar's name" {...register('officier_etat_civil')} />

        <h3 className="mt-2 text-sm font-bold uppercase tracking-wide text-navy-500">Situation sanitaire / Health situation</h3>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Input label="Groupe sanguin / Blood type" placeholder="Ex. O+" {...register('groupe_sanguin')} />
          <Select label="Aptitude / Fitness" {...register('aptitude')}>
            <option value="apte">Apte / Fit</option>
            <option value="inapte">Inapte / Unfit</option>
          </Select>
        </div>
        <Textarea label="Allergies" {...register('allergies')} />
        <Textarea label="Situation sanitaire / Health situation" {...register('situation_sanitaire')} />

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            Annuler / Cancel
          </Button>
          <Button type="submit" disabled={isSubmitting}>
            {isSubmitting ? 'Envoi… / Sending…' : 'Transmettre pour validation / Submit for approval'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function FinanceCard({ eleveId }: { eleveId: number }) {
  const { data: finance, isLoading } = useQuery({ queryKey: ['parent-finance', eleveId], queryFn: () => fetchFinanceEnfant(eleveId) })

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <Wallet className="h-4 w-4" />
        Situation financière / Financial situation
      </h2>
      {isLoading ? (
        <Spinner />
      ) : !finance ? (
        <p className="text-sm text-navy-400">Aucune année scolaire active pour l'instant. / No active school year at the moment.</p>
      ) : (
        <>
          <dl className="mb-4 grid grid-cols-2 gap-4 rounded-xl bg-cream-100 p-3 text-center sm:grid-cols-3 xl:grid-cols-5">
            {[
              ['Total dû / Total due', francs(finance.total_du), 'text-navy-700'],
              ['Déjà versé / Already paid', francs(finance.total_paye), 'text-green-600'],
              [
                'Dette antérieure / Previous debt',
                francs(finance.dette_anterieure_restante),
                finance.dette_anterieure_restante > 0 ? 'text-red-500' : 'text-green-600',
              ],
              ['Reste de l’année / Current year balance', francs(finance.reste_scolarite_a_payer), finance.reste_scolarite_a_payer > 0 ? 'text-red-500' : 'text-green-600'],
              ['Reste total / Total remaining', francs(finance.reste_a_payer), finance.reste_a_payer > 0 ? 'text-red-500' : 'text-green-600'],
              ['Statut / Status', finance.statut_paiement, 'text-navy-700'],
            ].map(([libelle, valeur, couleur]) => (
              <div key={libelle}>
                <dt className="text-[0.6875rem] uppercase tracking-wide text-navy-400">{libelle}</dt>
                <dd className={`text-sm font-bold whitespace-nowrap tabular-nums ${couleur}`}>{valeur}</dd>
              </div>
            ))}
          </dl>

          <div className="mb-4 rounded-xl bg-cream-50 p-3">
            <PaymentProgress paid={finance.total_paye} total={finance.total_du} />
          </div>

          {finance.echeancier?.actif && <Echeancier echeancier={finance.echeancier} />}

          {(finance.date_limite_paiement || finance.moratoire || finance.date_exclusion_insolvables) && (
            <div className="mb-4 flex flex-col gap-1.5 text-xs">
              {finance.date_limite_paiement && (
                <p className="text-navy-500">
                  Date limite de paiement / Payment deadline :{' '}
                  <span className="font-semibold text-navy-800">{new Date(finance.date_limite_paiement).toLocaleDateString('fr-FR')}</span>
                </p>
              )}
              {/* Un moratoire valide concerne cette famille précisément — il prime sur
                  la date d'exclusion générale de l'école, qui ne s'applique plus à elle. */}
              {finance.moratoire ? (
                <p className="rounded-lg bg-gold-50 px-3 py-2 text-gold-800">
                  Moratoire accordé jusqu'au / Moratorium granted until{' '}
                  <span className="font-semibold">{new Date(finance.moratoire.date_expiration).toLocaleDateString('fr-FR')}</span>
                  {finance.moratoire.motif ? ` · ${finance.moratoire.motif}` : ''}
                </p>
              ) : (
                finance.date_exclusion_insolvables && (
                  <p className="text-navy-500">
                    Date d'exclusion des insolvables / Non-payment exclusion date :{' '}
                    <span className="font-semibold text-navy-800">{new Date(finance.date_exclusion_insolvables).toLocaleDateString('fr-FR')}</span>
                  </p>
                )
              )}
            </div>
          )}

          {/* Sous sm : liste empilée plutôt qu'un tableau à scroller horizontalement —
              le parent consulte surtout depuis son téléphone. */}
          <div className="flex flex-col divide-y divide-navy-50 rounded-xl border border-navy-100 text-sm sm:hidden">
            {finance.rubriques.map((r) => (
              <div key={`${r.cle}:${r.dossier_frais_annexe_id ?? ''}`} className="flex flex-col gap-1.5 px-3 py-2.5">
                <span className="font-medium text-navy-800">{r.libelle}</span>
                <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 text-xs tabular-nums">
                  <span className="whitespace-nowrap text-navy-400">Dû / Due : <span className="text-navy-700">{francs(r.montant_du)}</span></span>
                  <span className="whitespace-nowrap text-navy-400">Payé / Paid : <span className="text-green-600">{francs(r.montant_paye)}</span></span>
                  <span className="whitespace-nowrap text-navy-400">Reste / Remaining : <span className="text-red-500">{francs(r.reste)}</span></span>
                </div>
              </div>
            ))}
          </div>

          <div className="hidden overflow-x-auto rounded-xl border border-navy-100 sm:block">
            <table className="w-full min-w-[26.25rem] text-xs">
              <thead className="bg-cream-50 text-[0.625rem] font-semibold uppercase tracking-wide text-navy-400">
                <tr>
                  <th className="px-2.5 py-2 text-left">Rubrique / Item</th>
                  <th className="px-2.5 py-2 text-right">Dû / Due</th>
                  <th className="px-2.5 py-2 text-right">Payé / Paid</th>
                  <th className="px-2.5 py-2 text-right">Reste / Remaining</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-navy-50">
                {finance.rubriques.map((r) => (
                  <tr key={`${r.cle}:${r.dossier_frais_annexe_id ?? ''}`}>
                    <td className="px-2.5 py-1.5 font-medium text-navy-800">{r.libelle}</td>
                    <td className="whitespace-nowrap px-2.5 py-1.5 text-right tabular-nums">{francs(r.montant_du)}</td>
                    <td className="whitespace-nowrap px-2.5 py-1.5 text-right tabular-nums text-green-600">{francs(r.montant_paye)}</td>
                    <td className="whitespace-nowrap px-2.5 py-1.5 text-right tabular-nums text-red-500">{francs(r.reste)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {finance.versements.length > 0 && (
            <div className="mt-4 flex flex-col divide-y divide-navy-50 text-sm">
              {finance.versements.map((v) => (
                <div key={v.numero_recu} className="flex items-center justify-between gap-2 py-2 first:pt-0">
                  <span className="text-navy-600">
                    {v.numero_recu} · {new Date(v.date_versement).toLocaleDateString('fr-FR')}
                  </span>
                  <span className="whitespace-nowrap font-semibold tabular-nums text-navy-800">{francs(v.montant)}</span>
                </div>
              ))}
            </div>
          )}
        </>
      )}
    </Card>
  )
}

const SEMAINE_LABEL: Record<keyof LeconsSemaine, string> = {
  precedente: 'Semaine précédente / Previous week',
  en_cours: 'Semaine en cours / Current week',
  suivante: 'Semaine suivante / Next week',
}

/** Formate une plage "24-30 août" / "24-30 Aug" plutôt que deux dates ISO complètes. */
function formaterPlage(debut: string, fin: string): string {
  const d = new Date(`${debut}T00:00:00`)
  const f = new Date(`${fin}T00:00:00`)
  const jour = (date: Date) => date.toLocaleDateString('fr-FR', { day: 'numeric' })
  const mois = (date: Date) => date.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' })
  return d.getMonth() === f.getMonth() ? `${jour(d)}–${mois(f)}` : `${mois(d)}–${mois(f)}`
}

/**
 * Ce que l'enfant doit voir en classe cette semaine, la précédente et la
 * suivante — pas le programme complet de l'année, qui ne parle qu'à
 * l'école. S'appuie sur `date_prevue`, renseignée leçon par leçon par
 * l'enseignant : une matière où l'enseignant ne la remplit pas n'apparaît
 * simplement pas ici cette semaine-là.
 */
function LeconsSemaineCard({ eleveId }: { eleveId: number }) {
  const [semaine, setSemaine] = useState<keyof LeconsSemaine>('en_cours')

  const { data, isLoading } = useQuery({
    queryKey: ['parent-lecons-semaine', eleveId],
    queryFn: () => fetchLeconsSemaineEnfant(eleveId),
  })

  const donnees: LeconsSemaine | null = data && !Array.isArray(data) ? data : null
  const courante = donnees?.[semaine]

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <GitBranch className="h-4 w-4" />
        Leçons prévues / Planned lessons
      </h2>

      {isLoading ? (
        <Spinner />
      ) : !donnees ? (
        <p className="text-sm text-navy-400">Aucune classe renseignée pour l'instant. / No class recorded yet.</p>
      ) : (
        <>
          <div className="mb-4 flex gap-1.5 rounded-xl bg-cream-100 p-1">
            {(Object.keys(SEMAINE_LABEL) as (keyof LeconsSemaine)[]).map((cle) => (
              <button
                key={cle}
                type="button"
                onClick={() => setSemaine(cle)}
                className={`flex-1 rounded-lg px-2 py-1.5 text-xs font-semibold transition-colors ${semaine === cle ? 'bg-white text-navy-800 shadow-soft' : 'text-navy-400 hover:text-navy-600'
                  }`}
              >
                {SEMAINE_LABEL[cle].split(' / ')[0]}
              </button>
            ))}
          </div>

          {courante && (
            <>
              <p className="mb-3 text-xs text-navy-400">{formaterPlage(courante.debut, courante.fin)}</p>
              {courante.lecons.length === 0 ? (
                <p className="text-sm text-navy-400">Aucune leçon prévue cette semaine-là. / No lesson planned for that week.</p>
              ) : (
                <ul className="flex flex-col divide-y divide-navy-50">
                  {courante.lecons.map((lecon) => (
                    <li key={lecon.id} className="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0">
                      <span
                        className={`flex h-6 w-6 flex-none items-center justify-center rounded-full text-xs font-semibold ${lecon.traitee ? 'bg-green-100 text-green-700' : 'bg-navy-50 text-navy-300'
                          }`}
                      >
                        {lecon.traitee && <Check className="h-3.5 w-3.5" />}
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className={`truncate text-sm ${lecon.traitee ? 'font-medium text-navy-800' : 'text-navy-600'}`}>{lecon.titre}</p>
                        <p className="truncate text-xs text-navy-400">{lecon.matiere}</p>
                      </div>
                      {lecon.traitee && <Badge tone="green">Faite / Done</Badge>}
                    </li>
                  ))}
                </ul>
              )}
            </>
          )}
        </>
      )}
    </Card>
  )
}

const MOIS_LABEL = ['Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc']

/** Pourcentage de jours présents parmi les jours ayant au moins un pointage — les absences justifiées comptent comme une absence : ce taux mesure une présence réelle, pas un taux "couvert par un motif". */
function tauxPresence(jours: JourAssiduite[]): number {
  if (jours.length === 0) return 0
  const presents = jours.filter((j) => j.statut === 'present').length
  return Math.round((presents / jours.length) * 100)
}

/**
 * Taux d'assiduité de l'enfant, à trois échelles : l'année scolaire active
 * en un chiffre, chaque mois en un coup d'œil, et le détail jour par jour
 * d'un mois choisi. S'appuie sur les mêmes pointages d'appel que la carte
 * "Assiduité et absences" ci-dessous, agrégés en taux plutôt que listés un
 * par un.
 */
function TauxAssiduiteCard({ eleveId }: { eleveId: number }) {
  const [moisOuvert, setMoisOuvert] = useState<string | null>(null)

  const { data: jours, isLoading } = useQuery({
    queryKey: ['parent-assiduite', eleveId],
    queryFn: () => fetchAssiduiteEnfant(eleveId),
  })

  const parMois = new Map<string, JourAssiduite[]>()
  for (const j of jours ?? []) {
    const cle = j.date.slice(0, 7)
    if (!parMois.has(cle)) parMois.set(cle, [])
    parMois.get(cle)!.push(j)
  }
  const mois = [...parMois.entries()].sort(([a], [b]) => b.localeCompare(a))

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <TrendingUp className="h-4 w-4" />
        Taux d'assiduité / Attendance rate
      </h2>

      {isLoading ? (
        <Spinner />
      ) : !jours || jours.length === 0 ? (
        <p className="text-sm text-navy-400">Aucun pointage relevé pour l'instant. / No attendance recorded yet.</p>
      ) : (
        <>
          <div className="mb-4 flex items-center justify-between rounded-xl bg-cream-100 px-4 py-3">
            <span className="text-sm font-semibold text-navy-700">Sur l'année / For the year</span>
            <span className="text-2xl font-bold tabular-nums text-navy-900">{tauxPresence(jours)}%</span>
          </div>

          <div className="flex flex-col divide-y divide-navy-50">
            {mois.map(([cle, joursMois]) => {
              const [annee, m] = cle.split('-')
              const taux = tauxPresence(joursMois)
              return (
                <button
                  key={cle}
                  type="button"
                  onClick={() => setMoisOuvert(cle)}
                  className="flex items-center justify-between gap-3 py-2.5 text-left first:pt-0 last:pb-0 transition-colors hover:bg-cream-50/80"
                >
                  <span className="text-sm font-medium text-navy-800">
                    {MOIS_LABEL[Number(m) - 1]} {annee}
                  </span>
                  <div className="flex flex-none items-center gap-2">
                    <div className="h-1.5 w-16 overflow-hidden rounded-full bg-navy-100 sm:w-24">
                      <div className={`h-full rounded-full ${taux >= 90 ? 'bg-green-500' : taux >= 75 ? 'bg-gold-500' : 'bg-red-500'}`} style={{ width: `${taux}%` }} />
                    </div>
                    <span className="w-10 text-right text-xs font-semibold tabular-nums text-navy-700">{taux}%</span>
                    <ChevronRight className="h-4 w-4 flex-none text-navy-300" />
                  </div>
                </button>
              )
            })}
          </div>
        </>
      )}

      {moisOuvert && (
        <DetailMoisModal
          cle={moisOuvert}
          jours={parMois.get(moisOuvert) ?? []}
          onClose={() => setMoisOuvert(null)}
        />
      )}
    </Card>
  )
}

const JOUR_STATUT: Record<JourAssiduite['statut'], { label: string; tone: 'green' | 'red' | 'gold' }> = {
  present: { label: 'Présent / Present', tone: 'green' },
  absent_justifiee: { label: 'Absence justifiée / Excused absence', tone: 'gold' },
  absent_non_justifiee: { label: 'Absence non justifiée / Unexcused absence', tone: 'red' },
}

/** Détail jour par jour d'un mois — la vue "par jour" demandée en plus des taux mensuel/annuel. */
function DetailMoisModal({ cle, jours, onClose }: { cle: string; jours: JourAssiduite[]; onClose: () => void }) {
  const [annee, m] = cle.split('-')
  const parDate = [...jours].sort((a, b) => b.date.localeCompare(a.date))

  return (
    <Modal title={`${MOIS_LABEL[Number(m) - 1]} ${annee} — ${tauxPresence(jours)}% de présence / attendance`} onClose={onClose}>
      <ul className="flex flex-col divide-y divide-navy-50">
        {parDate.map((j) => (
          <li key={j.date} className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
            <span className="text-sm font-medium text-navy-800">
              {new Date(`${j.date}T00:00:00`).toLocaleDateString('fr-FR', { weekday: 'short', day: 'numeric', month: 'short' })}
            </span>
            <Badge tone={JOUR_STATUT[j.statut].tone}>{JOUR_STATUT[j.statut].label}</Badge>
          </li>
        ))}
      </ul>
    </Modal>
  )
}

function AssiduiteCard({ eleveId }: { eleveId: number }) {
  const queryClient = useQueryClient()
  const [modalOuvert, setModalOuvert] = useState(false)

  const { data: absences, isLoading } = useQuery({ queryKey: ['parent-absences', eleveId], queryFn: () => fetchAbsencesEnfant(eleveId) })
  const { data: justifications } = useQuery({
    queryKey: ['parent-justifications', eleveId],
    queryFn: () => fetchJustificationsEnfant(eleveId),
  })

  const nonJustifiees = absences?.filter((a) => a.statut === 'absent' && !a.justifie).length ?? 0

  return (
    <Card>
      <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <h2 className="flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
          <CalendarX className="h-4 w-4" />
          Assiduité et absences / Attendance and absences
        </h2>
        <Button size="sm" variant="secondary" className="w-full sm:w-auto" onClick={() => setModalOuvert(true)}>
          Justifier une absence / Justify an absence
        </Button>
      </div>

      {isLoading ? (
        <Spinner />
      ) : !absences || absences.length === 0 ? (
        <p className="text-sm text-navy-400">Aucune absence relevée. / No absence recorded.</p>
      ) : (
        <>
          {nonJustifiees > 0 && (
            <p className="mb-3 rounded-xl bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
              {nonJustifiees} absence(s) non justifiée(s). / {nonJustifiees} unexcused absence(s).
            </p>
          )}
          <div className="flex flex-col divide-y divide-navy-50">
            {absences.map((a, i) => (
              <div key={i} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                <span className="text-navy-700">
                  {new Date(a.date).toLocaleDateString('fr-FR')} — {a.statut === 'retard' ? 'Retard / Late' : 'Absence / Absence'}
                  {a.remarque ? ` · ${a.remarque}` : ''}
                </span>
                <Badge tone={a.justifie ? 'green' : 'red'}>{a.justifie ? 'Justifiée / Excused' : 'Non justifiée / Unexcused'}</Badge>
              </div>
            ))}
          </div>
        </>
      )}

      {justifications && justifications.length > 0 && (
        <div className="mt-4 border-t border-navy-50 pt-4">
          <h3 className="mb-2 text-xs font-semibold uppercase tracking-wide text-navy-400">Justifications déposées / Submitted justifications</h3>
          <div className="flex flex-col divide-y divide-navy-50 text-sm">
            {justifications.map((j) => (
              <div key={j.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span className="text-navy-600">
                  {new Date(j.date_debut).toLocaleDateString('fr-FR')}
                  {j.date_fin !== j.date_debut ? ` – ${new Date(j.date_fin).toLocaleDateString('fr-FR')}` : ''} ·{' '}
                  {MOTIFS_JUSTIFICATION.find((m) => m.valeur === j.motif)?.libelle}
                </span>
                <Badge tone={j.statut === 'appliquee' ? 'green' : 'gold'}>
                  {j.statut === 'appliquee' ? 'Prise en compte / Accounted for' : 'En attente / Pending'}
                </Badge>
              </div>
            ))}
          </div>
        </div>
      )}

      {modalOuvert && (
        <JustifierAbsenceModal
          eleveId={eleveId}
          onClose={() => setModalOuvert(false)}
          onCreated={() => {
            queryClient.invalidateQueries({ queryKey: ['parent-justifications', eleveId] })
            queryClient.invalidateQueries({ queryKey: ['parent-absences', eleveId] })
          }}
        />
      )}
    </Card>
  )
}

function JustifierAbsenceModal({ eleveId, onClose, onCreated }: { eleveId: number; onClose: () => void; onCreated: () => void }) {
  const {
    register,
    handleSubmit,
    formState: { isSubmitting, errors },
  } = useForm<{ date_debut: string; date_fin: string; motif: MotifJustification; description: string }>()

  const onSubmit = async (values: { date_debut: string; date_fin: string; motif: MotifJustification; description: string }) => {
    try {
      await soumettreJustification(eleveId, {
        date_debut: values.date_debut,
        date_fin: values.date_fin || undefined,
        motif: values.motif,
        description: values.description || undefined,
      })
      succes("Justification transmise à l'établissement. / Justification submitted to the school.")
      onCreated()
      onClose()
    } catch (err) {
      erreur((err as ApiError).message)
    }
  }

  return (
    <Modal title="Justifier une absence / Justify an absence" onClose={onClose}>
      <form onSubmit={handleSubmit(onSubmit)} className="flex flex-col gap-4">
        <p className="text-xs text-navy-400">
          Dès que l'enseignant fera l'appel sur cette période, l'absence sera automatiquement marquée justifiée. / As soon
          as the teacher takes attendance for this period, the absence will automatically be marked as excused.
        </p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Input
            label="Du / From"
            type="date"
            error={errors.date_debut?.message}
            {...register('date_debut', { required: 'Requis. / Required.' })}
          />
          <Input label="Au (optionnel) / To (optional)" type="date" {...register('date_fin')} />
        </div>
        <Select label="Motif / Reason" error={errors.motif?.message} {...register('motif', { required: 'Requis. / Required.' })}>
          <option value="">Sélectionner… / Select…</option>
          {MOTIFS_JUSTIFICATION.map((m) => (
            <option key={m.valeur} value={m.valeur}>
              {m.libelle}
            </option>
          ))}
        </Select>
        <Textarea label="Précisions (optionnel) / Details (optional)" {...register('description')} />

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            Annuler / Cancel
          </Button>
          <Button type="submit" disabled={isSubmitting}>
            {isSubmitting ? 'Envoi… / Sending…' : 'Transmettre / Submit'}
          </Button>
        </div>
      </form>
    </Modal>
  )
}

function ObservationsCard({ eleveId }: { eleveId: number }) {
  const queryClient = useQueryClient()
  const [contenu, setContenu] = useState('')
  const [envoi, setEnvoi] = useState(false)

  const { data: observations, isLoading } = useQuery({
    queryKey: ['parent-observations', eleveId],
    queryFn: () => fetchObservationsEnfant(eleveId),
  })

  const envoyer = async () => {
    if (!contenu.trim()) return
    setEnvoi(true)
    try {
      await soumettreObservation(eleveId, contenu.trim())
      setContenu('')
      queryClient.invalidateQueries({ queryKey: ['parent-observations', eleveId] })
      succes('Observation transmise. / Observation submitted.')
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setEnvoi(false)
    }
  }

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <MessageSquare className="h-4 w-4" />
        Observations / Observations
      </h2>

      <div className="mb-4 flex flex-col gap-2.5 sm:flex-row sm:items-end">
        <div className="flex-1">
          <Textarea
            value={contenu}
            onChange={(e) => setContenu(e.target.value)}
            placeholder="Écrire une observation à l'attention de l'établissement… / Write a note for the school…"
            rows={3}
          />
        </div>
        <Button onClick={envoyer} disabled={envoi || !contenu.trim()} className="w-full sm:w-auto sm:flex-none">
          <Send className="h-4 w-4" />
          Envoyer / Send
        </Button>
      </div>

      {isLoading ? (
        <Spinner />
      ) : !observations || observations.length === 0 ? (
        <p className="px-1 text-sm text-navy-400">Aucune observation pour l'instant. / No observation yet.</p>
      ) : (
        <div className="flex flex-col divide-y divide-navy-50">
          {observations.map((o) => (
            <div key={o.id} className="flex flex-col gap-1.5 py-3 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-center gap-2">
                <Badge tone={o.origine === 'ecole' ? 'blue' : 'gold'}>
                  {o.origine === 'ecole' ? <ShieldCheck className="h-3 w-3" /> : <ShieldAlert className="h-3 w-3" />}
                  {o.origine === 'ecole' ? "L'établissement / The school" : 'Vous / You'}
                </Badge>
                <span className="text-xs text-navy-400">
                  {o.auteur} · {new Date(o.date).toLocaleString('fr-FR')}
                </span>
              </div>
              <p className="text-sm leading-relaxed text-navy-700">{o.contenu}</p>
            </div>
          ))}
        </div>
      )}
    </Card>
  )
}

const TENDANCE_ICON: Record<NonNullable<TendanceNote>, typeof TrendingUp> = {
  progression: TrendingUp,
  stagnation: ChevronRight,
  baisse: TrendingUp,
}

const TENDANCE_TONE: Record<NonNullable<TendanceNote>, 'green' | 'neutral' | 'red'> = {
  progression: 'green',
  stagnation: 'neutral',
  baisse: 'red',
}

/**
 * Notes de séquence de l'enfant (point 23) : tendance par matière et globale,
 * plus la moyenne et le rang de classe des séquences intermédiaires (la 1re du
 * trimestre, marquée `intermediaire` par l'API). Jamais de moyenne ni de rang
 * TRIMESTRIELS : ceux-là restent au bulletin officiel.
 */
function NotesCard({ eleveId }: { eleveId: number }) {
  const { t } = useTranslation()
  const { data, isLoading, error } = useQuery({
    queryKey: ['parent-notes', eleveId],
    queryFn: () => fetchNotesSequenceEnfant(eleveId),
  })

  const lignes = data?.matieres ?? data?.competences ?? []
  // L'API ne marque `intermediaire` que les séquences sans bulletin, et ne
  // renseigne leur moyenne qu'une fois au moins une note saisie.
  const sequencesIntermediaires = (data?.sequences ?? []).filter((s) => s.intermediaire && s.moyenne !== null)

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <TrendingUp className="h-4 w-4" />
        {t('parentNotes.title')}
      </h2>

      {isLoading ? (
        <Spinner />
      ) : error ? (
        <ErrorState message={error?.message} />
      ) : data?.bloque ? (
        <div className="flex flex-col items-center gap-2 rounded-lg bg-red-50 px-4 py-6 text-center">
          <Lock className="h-6 w-6 text-red-400" />
          <p className="text-sm font-semibold text-red-600">{t('parentNotes.bloque_titre')}</p>
          <p className="text-sm text-navy-500">
            {t('parentNotes.bloque_message', { montant: francs(data.reste_a_payer ?? 0) })}
          </p>
        </div>
      ) : (
        <div className="flex flex-col gap-3">
          {data && (
            <div className="flex items-center justify-between rounded-lg bg-navy-50 px-3 py-2">
              <span className="text-sm font-semibold text-navy-700">{t('parentNotes.tendance_generale_label')}</span>
              {/* `tendance_generale` est facultative dans la réponse ; le badge
                  sait déjà dire « indisponible », encore faut-il lui passer le
                  `null` qu'il attend plutôt qu'un `undefined`. */}
              <TendanceBadge tendance={data.tendance_generale ?? null} />
            </div>
          )}

          {sequencesIntermediaires.length > 0 && (
            <div className="flex flex-col gap-2 rounded-lg bg-navy-50 px-3 py-2">
              <span className="text-xs font-semibold uppercase tracking-wide text-navy-500">
                {t('parentNotes.sequences_intermediaires_label')}
              </span>
              <div className="flex flex-wrap gap-2">
                {sequencesIntermediaires.map((s) => (
                  <div key={s.id} className="flex min-w-[9rem] flex-1 flex-col gap-0.5 rounded-md bg-white px-3 py-2">
                    <span className="text-xs font-medium text-navy-500">{s.libelle}</span>
                    <span className="text-base font-bold text-navy-800">
                      {s.moyenne?.toFixed(2)}
                      <span className="ml-0.5 text-xs font-normal text-navy-400">/20</span>
                    </span>
                    {s.rang !== null && s.effectif_classe !== null && (
                      <span className="text-xs text-navy-500">
                        {t('parentNotes.rang_label')} :{' '}
                        <span className="font-semibold text-navy-700">{rangLabel(t, s.rang, s.effectif_classe)}</span>
                      </span>
                    )}
                  </div>
                ))}
              </div>
            </div>
          )}

          {lignes.length === 0 ? (
            <p className="px-1 text-sm text-navy-400">{t('parentNotes.aucune_note')}</p>
          ) : (
            <div className="flex flex-col divide-y divide-navy-50">
              {lignes.map((ligne) => {
                // Mode appréciation (maternelle) : des visages, pas de barème numérique.
                const bareme = ligne.mode === 'appreciation' ? null : (ligne.bareme ?? (ligne.matiere_id ? 20 : null))

                return (
                  <div key={ligne.matiere_id ?? ligne.competence_id} className="flex flex-col gap-1.5 py-2.5 first:pt-0 last:pb-0">
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-sm font-medium text-navy-700">
                        {ligne.matiere ?? ligne.competence}
                        {bareme !== null && <span className="ml-1 text-xs font-normal text-navy-400">/{bareme}</span>}
                      </span>
                      <TendanceBadge tendance={ligne.tendance} />
                    </div>
                    <div className="flex flex-wrap gap-2">
                      {ligne.notes.map((n) => {
                        const manquante = n.valeur == null && n.total == null && !n.appreciation

                        return (
                          <span
                            key={n.sequence_id}
                            className={`rounded-md px-2 py-0.5 text-xs ${
                              manquante ? 'bg-red-50 font-semibold text-red-600' : 'bg-navy-50 text-navy-500'
                            }`}
                            title={manquante ? t('parentNotes.note_manquante') : n.libelle}
                          >
                            {n.libelle} : {n.appreciation ? (n.appreciation.emoji ?? n.appreciation.label_fr) : (n.valeur ?? n.total ?? '—')}
                          </span>
                        )
                      })}
                    </div>
                    <VoletsDetail volets={ligne.volets} sequences={data?.sequences ?? []} />
                  </div>
                )
              })}
            </div>
          )}
        </div>
      )}
    </Card>
  )
}

/**
 * Ce que recouvre la note globale du primaire : oral, écrit, savoir-être,
 * pratique. Des familles la croyaient purement écrite — le bulletin papier le
 * détaille déjà, l'écran le taisait.
 *
 * Une seule séquence affichée (le cas courant) : une ligne par volet. Deux ou
 * plus : la séquence est rappelée devant chaque note, faute de quoi « 5 · 6 »
 * ne se lirait pas.
 */
function VoletsDetail({ volets, sequences }: {
  volets?: VoletNotesEnfant[]
  sequences: SequenceNotesEnfant[]
}) {
  const { t } = useTranslation()

  if (!volets?.length) return null

  // Rien de noté sur aucun volet : la ligne de total dit déjà « — », inutile
  // de la doubler d'un détail entièrement vide.
  if (volets.every((v) => v.notes.every((n) => n.valeur == null))) return null

  const libelleSequence = (sequenceId: number) =>
    sequences.find((s) => s.id === sequenceId)?.libelle ?? ''

  return (
    <div className="flex flex-col gap-1 rounded-md bg-cream-100 px-2.5 py-1.5">
      <span className="text-[0.6875rem] font-semibold uppercase tracking-wide text-navy-400">
        {t('parentNotes.detail_volets')}
      </span>
      <div className="flex flex-col gap-0.5">
        {volets.map((volet) => (
          <div key={volet.code} className="flex items-baseline justify-between gap-2 text-xs">
            {/* `whitespace-nowrap` : sans lui, « Savoir-être » se coupe au
                trait d'union sur un téléphone étroit. */}
            <span className="whitespace-nowrap text-navy-500">
              {t(`parentNotes.volet_${volet.code}`)}
              {volet.bareme !== null && (
                <span className="ml-1 text-navy-400">/{volet.bareme}</span>
              )}
            </span>
            <span className="flex flex-wrap justify-end gap-x-2 tabular-nums font-medium text-navy-700">
              {volet.notes.map((n) => (
                <span key={n.sequence_id}>
                  {volet.notes.length > 1 && (
                    <span className="mr-1 font-normal text-navy-400">{libelleSequence(n.sequence_id)} :</span>
                  )}
                  {n.valeur ?? '—'}
                </span>
              ))}
            </span>
          </div>
        ))}
      </div>
    </div>
  )
}

/**
 * « 1er/42 », « 5e/42 » — `effectif` ne compte que les élèves notés sur la
 * séquence, la saisie pouvant être encore ouverte.
 */
function rangLabel(t: TFunction, rang: number, effectif: number): string {
  return rang === 1
    ? t('parentNotes.rang_premier', { effectif })
    : t('parentNotes.rang_valeur', { rang, effectif })
}

function TendanceBadge({ tendance }: { tendance: TendanceNote }) {
  const { t } = useTranslation()

  if (!tendance) return <span className="text-xs text-navy-400">{t('parentNotes.tendance_indisponible')}</span>

  const Icon = TENDANCE_ICON[tendance]

  return (
    <Badge tone={TENDANCE_TONE[tendance]}>
      <Icon className={`h-3 w-3 ${tendance === 'baisse' ? 'rotate-90' : ''}`} />
      {t(`parentNotes.tendance_${tendance}`)}
    </Badge>
  )
}

function EmploiDuTempsCard({ eleveId }: { eleveId: number }) {
  const { t } = useTranslation()
  const { data: creneaux, isLoading } = useQuery({
    queryKey: ['parent-emploi-du-temps', eleveId],
    queryFn: () => fetchEmploiDuTempsEnfant(eleveId),
  })

  return (
    <Card>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
        <h2 className="flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
          <CalendarClock className="h-4 w-4" />
          Emploi du temps / Timetable
        </h2>
        <Button size="sm" variant="secondary" onClick={() => ouvrirDocument(emploiDuTempsPdfEnfantUrl(eleveId), undefined, undefined, 'Emploi du temps / Timetable')}>
          <FileDown className="h-4 w-4" />
          Télécharger / Download
        </Button>
      </div>
      {isLoading ? (
        <Spinner />
      ) : !creneaux || creneaux.length === 0 ? (
        <p className="text-sm text-navy-400">Aucun emploi du temps renseigné pour l'instant. / No timetable recorded yet.</p>
      ) : (
        <div className="flex flex-col divide-y divide-navy-50">
          {/* Le nom du jour passe déjà par i18n (`t()`) : il suit la bascule
              FR/EN existante plutôt qu'un texte bilingue figé. */}
          {JOURS.filter((j) => creneaux.some((c) => c.jour === j.valeur)).map((j) => (
            <div key={j.valeur} className="py-2.5 first:pt-0 last:pb-0">
              <h3 className="mb-1.5 text-xs font-semibold uppercase tracking-wide text-navy-400">
                {t(`emploiDuTemps.jours.${j.libelle}`)}
              </h3>
              <div className="flex flex-col gap-1.5">
                {creneaux
                  .filter((c) => c.jour === j.valeur)
                  .map((c) => (
                    <div key={c.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                      <span className="text-navy-700">
                        {c.heure_debut}–{c.heure_fin} · {c.matiere || '—'}
                        {c.salle ? ` · ${c.salle}` : ''}
                      </span>
                      <span className="text-xs text-navy-400">{c.enseignant || '—'}</span>
                    </div>
                  ))}
              </div>
            </div>
          ))}
        </div>
      )}
    </Card>
  )
}

function InfirmerieCard({ eleveId }: { eleveId: number }) {
  const { data: visites, isLoading } = useQuery({
    queryKey: ['parent-visites-infirmerie', eleveId],
    queryFn: () => fetchVisitesInfirmerieEnfant(eleveId),
  })

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <Stethoscope className="h-4 w-4 text-gold-500" />
        Passages à l'infirmerie / School nurse visits
      </h2>
      {isLoading ? (
        <Spinner />
      ) : !visites || visites.length === 0 ? (
        <p className="text-sm text-navy-400">Aucun passage à l'infirmerie relevé. / No school nurse visit recorded.</p>
      ) : (
        <div className="flex flex-col divide-y divide-navy-50">
          {visites.map((v) => (
            <div key={v.id} className="flex flex-col gap-1 py-2.5 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-sm font-semibold text-navy-800">
                  {new Date(v.date_visite).toLocaleString('fr-FR')}
                </span>
                {v.raison && <Badge tone="gold">{v.raison}</Badge>}
              </div>
              {v.malaises.length > 0 && (
                <p className="text-xs text-navy-500">{v.malaises.map((m) => m.label_fr).join(', ')}</p>
              )}
              {v.soins_prodiges && <p className="text-sm text-navy-700">{v.soins_prodiges}</p>}
            </div>
          ))}
        </div>
      )}
    </Card>
  )
}

function DisciplineCard({ eleveId }: { eleveId: number }) {
  const { data: dossier, isLoading } = useQuery({
    queryKey: ['parent-sanctions', eleveId],
    queryFn: () => fetchSanctionsEnfant(eleveId),
  })

  return (
    <Card>
      <h2 className="mb-4 flex items-center gap-2 text-sm font-bold uppercase tracking-wide text-navy-500">
        <Gavel className="h-4 w-4" />
        Discipline
      </h2>
      {isLoading ? (
        <Spinner />
      ) : !dossier || dossier.sanctions.length === 0 ? (
        <p className="text-sm text-navy-400">Rien à signaler. / Nothing to report.</p>
      ) : (
        <>
          {dossier.est_exclu && (
            <p className="mb-3 flex items-center gap-2 rounded-xl bg-red-50 px-3.5 py-2.5 text-sm text-red-700">
              <ShieldAlert className="h-4 w-4 flex-none" />
              Exclusion en cours / Ongoing exclusion{dossier.motif_exclusion ? ` — ${dossier.motif_exclusion}` : ''}
            </p>
          )}
          <div className="flex flex-col divide-y divide-navy-50">
            {dossier.sanctions.map((s) => (
              <div key={s.id} className="flex flex-col gap-1 py-2.5 first:pt-0 last:pb-0">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="text-sm font-semibold text-navy-800">
                    {new Date(s.date_sanction).toLocaleDateString('fr-FR')} — {s.type}
                  </span>
                  <Badge tone={s.statut === 'confirmee' ? 'red' : 'gold'}>{s.statut}</Badge>
                </div>
                <p className="text-sm text-navy-700">{s.motif}</p>
              </div>
            ))}
          </div>
        </>
      )}
    </Card>
  )
}

/** Couleur et libellé d'une échéance, selon où en est la famille. */
const ETATS_TRANCHE: Record<StatutTranche, { libelle: string; classe: string; pastille: string }> = {
  soldee: { libelle: 'Réglée / Paid', classe: 'text-green-700', pastille: 'bg-green-500' },
  en_retard: { libelle: 'En retard / Overdue', classe: 'text-red-600', pastille: 'bg-red-500' },
  partielle: { libelle: 'Partielle / Partial', classe: 'text-gold-700', pastille: 'bg-gold-500' },
  a_venir: { libelle: 'À venir / Upcoming', classe: 'text-navy-500', pastille: 'bg-navy-300' },
}

function dateCourte(valeur: string | null): string {
  return valeur ? new Date(valeur).toLocaleDateString('fr-FR', { timeZone: 'Africa/Douala' }) : '—'
}

/** Compte à rebours jusqu'à l'échéance d'une tranche, ou le retard si elle est dépassée — bilingue comme le reste du portail parent. */
function BadgeJoursRestants({ joursRestants }: { joursRestants: number }) {
  if (joursRestants === 0) {
    return <span className="w-fit rounded-full bg-gold-50 px-2 py-0.5 text-xs font-semibold text-gold-800">
      À régler aujourd’hui / Due today
    </span>
  }
  if (joursRestants < 0) {
    const n = Math.abs(joursRestants)
    return (
      <span className="w-fit rounded-full bg-red-50 px-2 py-0.5 text-[0.6875rem] font-semibold text-red-600">
        En retard de {n} jour{n > 1 ? 's' : ''} / {n} day{n > 1 ? 's' : ''} overdue
      </span>
    )
  }

  const proche = joursRestants <= 3
  return (
    <span
      className={`w-fit rounded-full px-2 py-0.5 text-[0.6875rem] font-semibold ${
        proche ? 'bg-gold-50 text-gold-700' : 'bg-navy-50 text-navy-500'
      }`}
    >
      {joursRestants} jour{joursRestants > 1 ? 's' : ''} restant{joursRestants > 1 ? 's' : ''} / {joursRestants} day
      {joursRestants > 1 ? 's' : ''} remaining
    </span>
  )
}

/**
 * Échéancier de la scolarité tel que la famille le lit : ce qui est dû, à
 * quelle date, et ce qui reste sur chaque tranche.
 *
 * Affiché seulement quand l'école a découpé son année ; sinon la carte s'en
 * tient à la date limite unique, comme auparavant.
 */
function Echeancier({ echeancier }: { echeancier: EcheancierType }) {
  const prochaine = echeancier.prochaine_echeance
  const today = usePaymentDay()

  return (
    <div className="mb-4 flex flex-col gap-2 rounded-xl border border-navy-100 bg-white/70 p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-wide text-navy-500">
          <CalendarClock className="h-3.5 w-3.5" />
          Échéancier / Payment schedule
        </h3>
        {echeancier.retard > 0 ? (
          <span className="rounded-full bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-600">
            {francs(echeancier.retard)} en retard / overdue
          </span>
        ) : (
          <span className="rounded-full bg-green-50 px-2.5 py-1 text-xs font-semibold text-green-700">
            À jour / Up to date
          </span>
        )}
      </div>

      {prochaine && prochaine.statut !== 'soldee' && (
        <p className="text-xs text-navy-500">
          Prochaine échéance / Next due date : <span className="font-semibold text-navy-800">{prochaine.libelle}</span> —{' '}
          {francs(prochaine.reste)} avant le / before{' '}
          <span className="font-semibold text-navy-800">{dateCourte(prochaine.date_echeance)}</span>
        </p>
      )}

      <ul className="flex flex-col divide-y divide-navy-50">
        {echeancier.tranches.map((tranche) => {
          const etat = ETATS_TRANCHE[tranche.statut]
          const jours = paymentDaysRemaining(tranche.date_echeance, today)

          return (
            <li key={tranche.id} className="flex flex-col gap-2 py-3 text-sm">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <span className="flex min-w-0 items-center gap-2">
                  <span className={`h-2 w-2 flex-none rounded-full ${etat.pastille}`} />
                  <span className="flex min-w-0 flex-col">
                    <span className="truncate font-medium text-navy-800">{tranche.libelle}</span>
                    <span className="text-[0.6875rem] text-navy-400">{dateCourte(tranche.date_echeance)}</span>
                    {jours != null && tranche.statut !== 'soldee' && (
                      <BadgeJoursRestants joursRestants={jours} />
                    )}
                    {jours == null && tranche.statut !== 'soldee' && <span className="text-xs text-navy-400">Sans date limite / No due date</span>}
                  </span>
                </span>
                <span className="flex flex-col items-end">
                  <span className="whitespace-nowrap text-sm font-bold tabular-nums text-navy-900">{francs(tranche.montant)}</span>
                  <span className={`text-right text-[0.6875rem] font-semibold ${etat.classe}`}>
                    {tranche.reste > 0 ? `${etat.libelle} · reste / remaining ${francs(tranche.reste)}` : etat.libelle}
                  </span>
                </span>
              </div>
              <PaymentProgress paid={tranche.montant_paye} total={tranche.montant} label={tranche.libelle} showLabel={false} />
            </li>
          )
        })}
      </ul>

      {echeancier.delai_grace > 0 && (
        <p className="text-[0.6875rem] text-navy-400">
          Un délai de {echeancier.delai_grace} jour(s) est accordé après chaque échéance. / A grace period of{' '}
          {echeancier.delai_grace} day(s) is granted after each due date.
        </p>
      )}
    </div>
  )
}

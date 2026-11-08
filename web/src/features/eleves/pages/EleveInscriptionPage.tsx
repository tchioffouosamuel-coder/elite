import { Controller, useForm, useFieldArray, type Control, type UseFormRegister, type UseFormSetValue, type UseFormWatch, type FieldErrors } from 'react-hook-form'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import type { TFunction } from 'i18next'
import { useEffect, useMemo, useState } from 'react'
import { ArrowLeft, Plus, Receipt, Star, Trash2 } from 'lucide-react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { clsx } from 'clsx'
import { StepForm } from '@/shared/ui/StepForm'
import { Input, MontantInput, Select, useMontantSaisie } from '@/shared/ui/Field'
import { Button } from '@/shared/ui/Button'
import { PageHeader } from '@/shared/ui/PageHeader'
import { Card } from '@/shared/ui/Card'
import { Spinner } from '@/shared/ui/Feedback'
import { fetchClasses, fetchNiveaux } from '@/features/classes/api'
import { createEleve, updateEleve, fetchEleve, rechercheTuteurs, rechercherMatriculeNational, fetchValeursSuggerees, type ElevePayload, type TuteurSuggestion, type MatriculeNationalResult, type ChampValeurSuggeree } from '@/features/eleves/api'
import { NB_TELEPHONES_MIN, telephonesParDefaut, completerTelephones, type TelephoneEntry } from '@/features/eleves/lib/telephones'
import { ClasseNiveauPicker } from '@/features/eleves/components/ClasseNiveauPicker'
import {
    fetchTarifs,
    fetchDossier,
    encaisser,
    francs,
    ventilerAutomatiquement,
    MODES,
    type DossierScolarite,
    type LigneVentilation,
    type ModePaiement,
} from '@/features/finance/api'
import { useAuthStore } from '@/shared/store/authStore'
import type { ApiError } from '@/shared/types/api'
import { succes } from '@/shared/lib/alertes'
import { ouvrirDocument } from '@/shared/lib/download'
import { termeApprenant } from '@/shared/i18n/learnerTerms'

function useLienParenteOptions() {
    const { t } = useTranslation()
    return [
        { value: 'père', label: t('eleves.inscription.lien_pere') },
        { value: 'mère', label: t('eleves.inscription.lien_mere') },
        { value: 'tuteur', label: t('eleves.inscription.lien_tuteur') },
        { value: 'autre', label: t('eleves.inscription.lien_autre') },
    ]
}

type TuteurTelephoneFormData = TelephoneEntry

interface TuteurFormData {
    // Renseigné uniquement quand une suggestion de l'autocomplétion a été
    // choisie — sinon la saisie est traitée comme un nouveau tuteur.
    tuteur_id?: number
    nom_complet: string
    telephones: TuteurTelephoneFormData[]
    profession?: string
    lien_parente?: string
    // Précision libre saisie quand `lien_parente` vaut "autre" — combinée avec
    // lui à la soumission ("autre: <précision>"), jamais envoyée telle quelle.
    lien_parente_autre?: string
    is_principal?: boolean
}

/**
 * Type du formulaire, distinct de `ElevePayload` : le champ `lien_parente_autre`
 * n'existe que côté saisie (fusionné dans `lien_parente` à la soumission), et
 * `refugie`/`deplace_interne` transitent par `''` tant que le select n'a pas
 * été choisi — deux états que l'API elle-même n'accepte pas.
 */
interface EleveFormValues {
    nom_complet: string
    matricule_national?: string
    sexe: 'M' | 'F' | ''
    date_naissance?: string
    lieu_naissance?: string
    numero_acte_naissance?: string
    ecole_precedente?: string
    lieu_ecole_precedente?: string
    moyenne_entree?: number
    rang_entree?: string
    adresse?: string
    refugie?: 'Oui' | 'Non' | ''
    deplace_interne?: 'Oui' | 'Non' | ''
    bororo?: 'Oui' | 'Non' | ''
    baka?: 'Oui' | 'Non' | ''
    classe_id?: number
    tuteurs: TuteurFormData[]
    // Étape facultative : ne déclenche un encaissement que si un montant est saisi.
    paiement_montant?: number
    paiement_mode?: ModePaiement
    paiement_date?: string
    paiement_reference?: string
    paiement_note?: string
}

/**
 * Champ nom du tuteur avec autocomplétion : recherche les tuteurs déjà
 * connus de l'école dès 2 caractères saisis (debounce 300ms). Choisir une
 * suggestion renseigne `tuteur_id` et recopie ses informations (profession,
 * numéros) ; toute frappe ultérieure dans le champ efface `tuteur_id` — la
 * saisie redevient alors celle d'un nouveau tuteur, comme demandé.
 */
function TuteurNomAutocomplete({
    index,
    register,
    setValue,
    watch,
    error,
    t,
}: {
    index: number
    register: UseFormRegister<EleveFormValues>
    setValue: UseFormSetValue<EleveFormValues>
    watch: UseFormWatch<EleveFormValues>
    error?: string
    t: TFunction
}) {
    const [terme, setTerme] = useState('')
    const [termeDebounce, setTermeDebounce] = useState('')
    const [ouvert, setOuvert] = useState(false)
    const tuteurId = watch(`tuteurs.${index}.tuteur_id`)

    useEffect(() => {
        const minuteur = setTimeout(() => setTermeDebounce(terme.trim()), 300)
        return () => clearTimeout(minuteur)
    }, [terme])

    const { data: suggestions, isFetching } = useQuery({
        queryKey: ['tuteurs-recherche', termeDebounce],
        queryFn: () => rechercheTuteurs(termeDebounce),
        enabled: ouvert && !tuteurId && termeDebounce.length >= 2,
    })

    const champ = register(`tuteurs.${index}.nom_complet` as const, { required: t('eleves.inscription.tuteur_nom_complet_required') })

    const choisir = (suggestion: TuteurSuggestion) => {
        setValue(`tuteurs.${index}.tuteur_id`, suggestion.id, { shouldDirty: true })
        setValue(`tuteurs.${index}.nom_complet`, suggestion.nom_complet, { shouldDirty: true })
        setValue(`tuteurs.${index}.profession`, suggestion.profession ?? '', { shouldDirty: true })
        const telephones = suggestion.telephones.length > 0
            ? suggestion.telephones.map((tel) => ({ numero: tel.numero, is_principal: tel.is_principal }))
            : suggestion.telephone
                ? [{ numero: suggestion.telephone, is_principal: true }]
                : []
        setValue(`tuteurs.${index}.telephones`, completerTelephones(telephones), { shouldDirty: true })
        setOuvert(false)
    }

    const afficherSuggestions = ouvert && !tuteurId && termeDebounce.length >= 2 && (suggestions?.length ?? 0) > 0

    return (
        <div className="relative">
            <Input
                label={t('eleves.inscription.champ_nom_complet')}
                placeholder={t('eleves.inscription.champ_nom_complet')}
                autoComplete="off"
                error={error}
                {...champ}
                onChange={(e) => {
                    champ.onChange(e)
                    setValue(`tuteurs.${index}.tuteur_id`, undefined)
                    setTerme(e.target.value)
                    setOuvert(true)
                }}
                onFocus={() => setOuvert(true)}
                onBlur={(e) => {
                    champ.onBlur(e)
                    // Laisse le `onClick` d'une suggestion s'exécuter avant de fermer la liste.
                    setTimeout(() => setOuvert(false), 150)
                }}
            />
            {tuteurId && (
                <p className="mt-1 text-xs font-medium text-green-600">{t('eleves.inscription.tuteur_existant_selectionne')}</p>
            )}
            {afficherSuggestions && (
                <ul className="absolute z-20 mt-1 w-full overflow-hidden rounded-xl border border-navy-100 bg-white py-1 shadow-lifted">
                    {suggestions!.map((suggestion) => (
                        <li key={suggestion.id}>
                            <button
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => choisir(suggestion)}
                                className="flex w-full flex-col items-start gap-0.5 px-3 py-2 text-left text-sm hover:bg-cream-100"
                            >
                                <span className="font-medium text-navy-900">{suggestion.nom_complet}</span>
                                {(suggestion.telephones[0]?.numero || suggestion.telephone) && (
                                    <span className="text-xs text-navy-400">
                                        {suggestion.telephones.find((tel) => tel.is_principal)?.numero ?? suggestion.telephones[0]?.numero ?? suggestion.telephone}
                                    </span>
                                )}
                            </button>
                        </li>
                    ))}
                    {isFetching && <li className="px-3 py-2 text-xs text-navy-300">{t('common.loading')}</li>}
                </ul>
            )}
        </div>
    )
}

/**
 * Liste des numéros de téléphone d'un tuteur : au moins 3 champs, extensibles,
 * avec une seule case "principal" cochable à la fois (comportement de radio
 * bouton implémenté à la main pour rester un simple tableau `boolean`).
 */
function TuteurTelephonesFields({
    control,
    index,
    register,
    setValue,
    errors,
    t,
}: {
    control: Control<EleveFormValues>
    index: number
    register: UseFormRegister<EleveFormValues>
    setValue: UseFormSetValue<EleveFormValues>
    errors: FieldErrors<EleveFormValues>
    t: TFunction
}) {
    const { fields, append, remove } = useFieldArray({ control, name: `tuteurs.${index}.telephones` })

    const marquerPrincipal = (i: number) => {
        fields.forEach((_, j) => setValue(`tuteurs.${index}.telephones.${j}.is_principal`, j === i, { shouldDirty: true }))
    }

    const supprimer = (i: number) => {
        const etaitPrincipal = fields[i] && (fields[i] as unknown as TuteurTelephoneFormData).is_principal
        remove(i)
        if (etaitPrincipal) setValue(`tuteurs.${index}.telephones.0.is_principal`, true, { shouldDirty: true })
    }

    return (
        <div className="flex flex-col gap-2">
            <span className="text-xs font-semibold uppercase tracking-wide text-navy-500">{t('eleves.inscription.telephones_label')}</span>
            {fields.map((field, i) => (
                <div key={field.id} className="flex items-center gap-2">
                    <input
                        type="tel"
                        placeholder={t('eleves.inscription.telephone_placeholder')}
                        {...register(`tuteurs.${index}.telephones.${i}.numero` as const, {
                            required: i < NB_TELEPHONES_MIN ? t('eleves.inscription.telephone_required') : false,
                        })}
                        className="w-full rounded-xl border border-navy-200 bg-white px-3.5 py-2.5 text-sm text-navy-900 shadow-soft transition-colors placeholder:text-navy-300 focus:border-navy-400 focus:outline-none focus:ring-4 focus:ring-navy-100"
                    />
                    <button
                        type="button"
                        onClick={() => marquerPrincipal(i)}
                        title={t('eleves.inscription.telephone_principal')}
                        className="flex-none rounded-lg p-2 text-navy-300 hover:bg-gold-50 hover:text-gold-500"
                    >
                        <Star className={clsx('h-4 w-4', (field as unknown as TuteurTelephoneFormData).is_principal && 'fill-gold-400 text-gold-500')} />
                    </button>
                    {fields.length > NB_TELEPHONES_MIN && (
                        <button
                            type="button"
                            onClick={() => supprimer(i)}
                            className="flex-none rounded-lg p-2 text-navy-300 hover:bg-red-100 hover:text-red-500"
                        >
                            <Trash2 className="h-4 w-4" />
                        </button>
                    )}
                </div>
            ))}
            {errors.tuteurs?.[index]?.telephones?.[0]?.numero && (
                <span className="text-xs font-medium text-red-500">{t('eleves.inscription.telephones_min', { min: NB_TELEPHONES_MIN })}</span>
            )}
            <button
                type="button"
                onClick={() => append({ numero: '', is_principal: false })}
                className="inline-flex w-fit items-center gap-1.5 rounded-lg px-2 py-1 text-xs font-semibold text-navy-500 hover:bg-navy-50 hover:text-navy-700"
            >
                <Plus className="h-3.5 w-3.5" />
                {t('eleves.inscription.ajouter_telephone')}
            </button>
        </div>
    )
}

/** Chemins de champ texte pouvant être branchés sur `ValeurSuggereeInput`. */
type ValeurSuggereeNom = 'lieu_naissance' | 'adresse' | `tuteurs.${number}.profession`

/**
 * Champ texte avec suggestions "douces" tirées des valeurs déjà saisies pour
 * ce champ dans l'école (lieu de naissance, adresse, profession…). Ouvertes
 * dès le focus — vide, l'API renvoie les valeurs les plus fréquentes/récentes
 * — puis affinées par sous-chaîne dès la frappe (debounce 300ms, comme
 * `TuteurNomAutocomplete`). Cliquer une suggestion remplit le champ, qui
 * reste librement modifiable : ce n'est jamais une contrainte de valeur.
 */
function ValeurSuggereeInput({
    name,
    champApi,
    label,
    placeholder,
    error,
    register,
    setValue,
    watch,
    t,
}: {
    name: ValeurSuggereeNom
    champApi: ChampValeurSuggeree
    label: string
    placeholder?: string
    error?: string
    register: UseFormRegister<EleveFormValues>
    setValue: UseFormSetValue<EleveFormValues>
    watch: UseFormWatch<EleveFormValues>
    t: TFunction
}) {
    const valeur = (watch(name) ?? '') as string
    const [termeDebounce, setTermeDebounce] = useState('')
    const [ouvert, setOuvert] = useState(false)

    useEffect(() => {
        const minuteur = setTimeout(() => setTermeDebounce(valeur.trim()), 300)
        return () => clearTimeout(minuteur)
    }, [valeur])

    const { data: suggestions, isFetching } = useQuery({
        queryKey: ['valeurs-suggerees', champApi, termeDebounce],
        queryFn: () => fetchValeursSuggerees(champApi, termeDebounce || undefined),
        enabled: ouvert,
    })

    const champ = register(name)

    const afficherSuggestions = ouvert && (suggestions?.length ?? 0) > 0

    return (
        <div className="relative">
            <Input
                label={label}
                placeholder={placeholder}
                autoComplete="off"
                error={error}
                {...champ}
                onFocus={() => setOuvert(true)}
                onBlur={(e) => {
                    champ.onBlur(e)
                    // Laisse le `onClick` d'une suggestion s'exécuter avant de fermer la liste.
                    setTimeout(() => setOuvert(false), 150)
                }}
            />
            {afficherSuggestions && (
                <ul className="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto overflow-x-hidden rounded-xl border border-navy-100 bg-white py-1 shadow-lifted">
                    {suggestions!.map((suggestion) => (
                        <li key={suggestion}>
                            <button
                                type="button"
                                onMouseDown={(e) => e.preventDefault()}
                                onClick={() => {
                                    setValue(name, suggestion, { shouldDirty: true })
                                    setOuvert(false)
                                }}
                                className="block w-full px-3 py-2 text-left text-sm text-navy-900 hover:bg-cream-100"
                            >
                                {suggestion}
                            </button>
                        </li>
                    ))}
                    {isFetching && <li className="px-3 py-2 text-xs text-navy-300">{t('common.loading')}</li>}
                </ul>
            )}
        </div>
    )
}

export function EleveInscriptionPage() {
    const { t } = useTranslation()
    const LIEN_PARENTE_OPTIONS = useLienParenteOptions()
    const navigate = useNavigate()
    const { id } = useParams<{ id: string }>()
    const eleveId = id ? Number(id) : undefined
    const queryClient = useQueryClient()
    const { data: classes } = useQuery({ queryKey: ['classes'], queryFn: () => fetchClasses() })
    const { data: niveaux } = useQuery({ queryKey: ['niveaux'], queryFn: () => fetchNiveaux() })
    const [matriculeNationalResultats, setMatriculeNationalResultats] = useState<MatriculeNationalResult[]>([])
    const [matriculeNationalErreur, setMatriculeNationalErreur] = useState<string | null>(null)
    const [matriculeNationalRechercheEnCours, setMatriculeNationalRechercheEnCours] = useState(false)

    // Récupérer l'élève si on est en édition — par son id directement : passer
    // par la liste paginée (même avec `tous: true`) rendait la fiche
    // introuvable dès que l'élève édité n'était pas dans le premier lot
    // (au-delà de `per_page`, ex. le 1001ᵉ élève de l'établissement).
    const { data: eleve, isLoading } = useQuery({
        queryKey: ['eleve', eleveId],
        queryFn: () => fetchEleve(eleveId!),
        enabled: !!eleveId,
    })
    const [currentStep, setCurrentStep] = useState(0)
    const [serverError, setServerError] = useState<string | null>(null)
    const [submitting, setSubmitting] = useState(false)

    // Valeurs par défaut de l'étape paiement facultative : espèces, aujourd'hui.
    const paiementDefaults = { paiement_mode: 'especes' as ModePaiement, paiement_date: new Date().toISOString().slice(0, 10) }

    const {
        register,
        control,
        handleSubmit,
        reset,
        trigger,
        getValues,
        setValue,
        formState: { errors },
        watch,
    } = useForm<EleveFormValues>({
        defaultValues: eleve
            ? {
                nom_complet: eleve.nom_complet,
                sexe: eleve.sexe,
                date_naissance: eleve.date_naissance ?? '',
                lieu_naissance: eleve.lieu_naissance ?? '',
                numero_acte_naissance: eleve.numero_acte_naissance ?? '',
                ecole_precedente: eleve.ecole_precedente ?? '',
                lieu_ecole_precedente: eleve.lieu_ecole_precedente ?? '',
                moyenne_entree: eleve.moyenne_entree ?? undefined,
                rang_entree: eleve.rang_entree ?? '',
                adresse: eleve.adresse ?? '',
                refugie: eleve.refugie ?? '',
                deplace_interne: eleve.deplace_interne ?? '',
                bororo: eleve.bororo ?? '',
                baka: eleve.baka ?? '',
                classe_id: eleve.classe?.id,
                tuteurs: eleve.tuteurs.map((tut) => ({
                    tuteur_id: tut.id,
                    nom_complet: tut.nom_complet,
                    telephones: completerTelephones(
                        tut.telephones.length > 0
                            ? tut.telephones.map((tel) => ({ numero: tel.numero, is_principal: tel.is_principal }))
                            : tut.telephone
                                ? [{ numero: tut.telephone, is_principal: true }]
                                : [],
                    ),
                    profession: tut.profession ?? '',
                    lien_parente: tut.lien_parente ?? '',
                    is_principal: tut.is_principal,
                })),
                ...paiementDefaults,
            }
            : { tuteurs: [], ...paiementDefaults },
    })

    // `defaultValues` n'est lu qu'au montage, or l'élève arrive après la requête :
    // sans ce reset, le formulaire d'édition s'ouvrirait vide (élève et tuteurs).
    useEffect(() => {
        if (!eleve) return
        reset({
            nom_complet: eleve.nom_complet,
            sexe: eleve.sexe,
            date_naissance: eleve.date_naissance ?? '',
            lieu_naissance: eleve.lieu_naissance ?? '',
            numero_acte_naissance: eleve.numero_acte_naissance ?? '',
            adresse: eleve.adresse ?? '',
            refugie: eleve.refugie ?? '',
            deplace_interne: eleve.deplace_interne ?? '',
            bororo: eleve.bororo ?? '',
            baka: eleve.baka ?? '',
            classe_id: eleve.classe?.id,
            tuteurs: eleve.tuteurs.map((tut) => ({
                tuteur_id: tut.id,
                nom_complet: tut.nom_complet,
                telephones: completerTelephones(
                    tut.telephones.length > 0
                        ? tut.telephones.map((tel) => ({ numero: tel.numero, is_principal: tel.is_principal }))
                        : tut.telephone
                            ? [{ numero: tut.telephone, is_principal: true }]
                            : [],
                ),
                profession: tut.profession ?? '',
                lien_parente: tut.lien_parente ?? '',
                is_principal: tut.is_principal,
            })),
            ...paiementDefaults,
        })
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [eleve, reset])

    const { fields, append, remove } = useFieldArray({ control, name: 'tuteurs' })
    const tuteurs = watch('tuteurs')
    const can = useAuthStore((s) => s.can)
    const ecoleActive = useAuthStore((s) => s.activeSchool())
    const matriculeNationalDisponible = eleve?.school?.type === 'secondaire' || (!eleve && (!ecoleActive || ecoleActive.type === 'secondaire'))

    const rechercherMatriculeNationalActuel = async () => {
        if (!matriculeNationalDisponible) return

        const nom = (watch('nom_complet') ?? '').trim()
        if (!nom) {
            setMatriculeNationalErreur(t('eleves.matricule_national_nom_requis'))
            return
        }

        setMatriculeNationalErreur(null)
        setMatriculeNationalRechercheEnCours(true)
        try {
            const resultats = await rechercherMatriculeNational(nom)
            setMatriculeNationalResultats(resultats)
            if (resultats.length === 0) {
                setMatriculeNationalErreur(t('eleves.matricule_national_aucun_resultat'))
            }
        } catch (err) {
            setMatriculeNationalResultats([])
            setMatriculeNationalErreur((err as ApiError).message || t('eleves.matricule_national_erreur'))
        } finally {
            setMatriculeNationalRechercheEnCours(false)
        }
    }

    const appliquerMatriculeNational = (resultat: MatriculeNationalResult) => {
        if (!resultat.matricule_national) return
        setValue('matricule_national', resultat.matricule_national, { shouldDirty: true })
        setMatriculeNationalResultats([])
        setMatriculeNationalErreur(null)
    }

    // Un tarif existe déjà pour la classe choisie : proposer l'encaissement
    // immédiat plutôt que de renvoyer l'utilisateur vers la caisse ensuite.
    const classeIdSelectionnee = watch('classe_id') ? Number(watch('classe_id')) : undefined

    // Sélection en deux temps : le niveau (6ème, CP…) d'abord, puis la classe
    // au sein de ce niveau — cf. demande d'afficher les effectifs par classe
    // avant de choisir. `niveauId` est un état transitoire, non envoyé à
    // l'API (seul `classe_id` l'est).
    const [niveauId, setNiveauId] = useState<number | undefined>(undefined)

    // Édition d'un élève déjà inscrit : déduire son niveau à partir de sa
    // classe actuelle pour préremplir l'étape scolarité correctement.
    useEffect(() => {
        if (niveauId !== undefined || !eleve?.classe || !classes) return
        const classeActuelle = classes.find((c) => c.id === eleve.classe!.id)
        if (classeActuelle?.niveau_id) setNiveauId(classeActuelle.niveau_id)
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [eleve, classes])

    const { data: tarifs } = useQuery({
        queryKey: ['tarifs'],
        queryFn: () => fetchTarifs(),
        enabled: can('finance.encaisser'),
    })
    const montantTarif = classeIdSelectionnee
        ? (tarifs?.classes.find((c) => c.id === classeIdSelectionnee)?.montant ?? tarifs?.tarif_par_defaut ?? null)
        : null
    const etapePaiementDisponible = can('finance.encaisser') && montantTarif != null && montantTarif > 0

    // L'élève doit exister avant d'ouvrir son dossier de scolarité : dès qu'on
    // avance vers l'étape paiement, il est enregistré immédiatement (cf.
    // `handleNext`) — exactement comme la page d'encaissement, qui n'opère
    // que sur un élève déjà persisté.
    const [eleveIdCree, setEleveIdCree] = useState<number | undefined>(undefined)
    const eleveIdActif = eleveIdCree ?? eleve?.id
    const [dossier, setDossier] = useState<DossierScolarite | null>(null)
    const [allocations, setAllocations] = useState<number[]>([])
    const [allocationsModifiees, setAllocationsModifiees] = useState(false)

    const rubriques = dossier?.rubriques ?? []
    const montantPaiement = Number(watch('paiement_montant') || 0)
    const resteApresPaiement = (dossier?.reste_a_payer ?? 0) - montantPaiement

    // La répartition suggérée suit le montant saisi tant que l'utilisateur n'a
    // pas encore touché aux champs — dès qu'il en modifie un, on ne l'écrase
    // plus pour ne pas effacer son ajustement (même logique qu'EncaissementPage).
    useEffect(() => {
        if (allocationsModifiees || rubriques.length === 0) return
        setAllocations(ventilerAutomatiquement(rubriques, montantPaiement))
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [montantPaiement, rubriques.length])

    const totalAlloue = useMemo(() => allocations.reduce((s, v) => s + (v || 0), 0), [allocations])
    const ventilationValide = rubriques.length === 0 || montantPaiement === 0 || totalAlloue === montantPaiement

    const construirePayload = (values: EleveFormValues): ElevePayload => {
        const tuteursPayload = (values.tuteurs ?? []).map((tuteur) => {
            const { lien_parente_autre, ...rest } = tuteur
            let lien_parente = rest.lien_parente

            if (lien_parente === 'autre' && lien_parente_autre) {
                lien_parente = `autre: ${lien_parente_autre}`
            }

            return { ...rest, lien_parente, telephones: rest.telephones.filter((tel) => tel.numero.trim() !== '') }
        })

        return {
            nom_complet: values.nom_complet,
            matricule_national: matriculeNationalDisponible ? (values.matricule_national?.trim() || null) : null,
            sexe: values.sexe as 'M' | 'F',
            date_naissance: values.date_naissance,
            lieu_naissance: values.lieu_naissance,
            numero_acte_naissance: values.numero_acte_naissance,
            ecole_precedente: values.ecole_precedente || undefined,
            lieu_ecole_precedente: values.lieu_ecole_precedente || undefined,
            moyenne_entree: values.moyenne_entree ?? undefined,
            rang_entree: values.rang_entree || undefined,
            adresse: values.adresse,
            refugie: values.refugie || null,
            deplace_interne: values.deplace_interne || null,
            bororo: values.bororo || null,
            baka: values.baka || null,
            classe_id: values.classe_id ? Number(values.classe_id) : null,
            tuteurs: tuteursPayload,
        }
    }

    /**
     * Garde de passage à l'étape suivante. Deux rôles : valider l'identité
     * avant de quitter cette étape (l'élève va être enregistré juste après),
     * et — en entrant dans l'étape paiement — enregistrer l'élève puis ouvrir
     * son dossier de scolarité pour afficher de vrais totaux et une vraie
     * répartition par rubrique, plutôt qu'un simple champ montant.
     */
    const handleNext = async (): Promise<boolean> => {
        if (steps[currentStep]?.id === 'identite') {
            const valide = await trigger(['nom_complet', 'sexe'])
            if (!valide) return false
        }

        if (steps[currentStep + 1]?.id === 'paiement') {
            setServerError(null)
            setSubmitting(true)
            try {
                const payload = construirePayload(getValues())
                const cible = eleveIdActif ? await updateEleve(eleveIdActif, payload) : await createEleve(payload)
                setEleveIdCree(cible.id)
                setDossier(await fetchDossier(cible.id))
                setAllocationsModifiees(false)
            } catch (err) {
                setServerError((err as ApiError).message)
                setSubmitting(false)
                return false
            }
            setSubmitting(false)
        }

        return true
    }

    const steps = [
        { id: 'identite', label: t('eleves.inscription.step_identite_label'), description: t('eleves.inscription.step_identite_description') },
        { id: 'scolarite', label: t('eleves.inscription.step_scolarite_label'), description: t('eleves.inscription.step_scolarite_description') },
        ...(etapePaiementDisponible
            ? [{ id: 'paiement', label: t('eleves.inscription.step_paiement_label'), description: t('eleves.inscription.step_paiement_description') }]
            : []),
        { id: 'tuteurs', label: t('eleves.inscription.step_tuteurs_label'), description: t('eleves.inscription.step_tuteurs_description') },
        { id: 'confirmation', label: t('eleves.inscription.step_confirmation_label'), description: t('eleves.inscription.step_confirmation_description') },
    ]

    const onSubmit = async (values: EleveFormValues) => {
        setServerError(null)

        if (dossier && montantPaiement > 0 && !ventilationValide) {
            setServerError(
                t('eleves.inscription.paiement_repartition_erreur', { alloue: francs(totalAlloue), montant: francs(montantPaiement) }),
            )
            return
        }

        setSubmitting(true)
        try {
            const payload = construirePayload(values)

            if (eleveIdActif) {
                await updateEleve(eleveIdActif, payload)
            } else {
                await createEleve(payload)
            }

            if (dossier && montantPaiement > 0) {
                const lignes: LigneVentilation[] | undefined =
                    rubriques.length > 0
                        ? rubriques
                            .map((r, i) => ({
                                affectation: r.cle,
                                dossier_frais_annexe_id: r.dossier_frais_annexe_id,
                                libelle: r.libelle,
                                montant: allocations[i] || 0,
                            }))
                            .filter((l) => l.montant > 0)
                        : undefined

                const { numero_recu, versement_id } = await encaisser(dossier.id, {
                    montant: montantPaiement,
                    mode: values.paiement_mode || 'especes',
                    date_versement: values.paiement_date || undefined,
                    reference_externe: values.paiement_reference || undefined,
                    note: values.paiement_note || undefined,
                    lignes,
                })
                ouvrirDocument(`/versements/${versement_id}/recu`)
                succes(t('finance.receipt_recorded', { numero: numero_recu }))
            } else {
                succes(eleve ? t('common.updated_successfully') : t('common.created_successfully'))
            }

            queryClient.invalidateQueries({ queryKey: ['eleves'] })
            navigate('/eleves')
        } catch (err) {
            setServerError((err as ApiError).message)
        } finally {
            setSubmitting(false)
        }
    }

    return (
        <div className="min-h-screen bg-navy-50 py-8 px-4">
            <Link to="/eleves" className="mb-2 flex items-center gap-1.5 text-sm font-medium text-navy-500 hover:text-navy-700">
                <ArrowLeft className="h-4 w-4" />
                {t('common.back')}
            </Link>
            <PageHeader
                titre={termeApprenant(t, eleve?.school?.type ?? ecoleActive?.type, eleve ? 'edit' : 'enroll')}
                sousTitre={eleve ? t('eleves.inscription.page_description_edit') : t('eleves.inscription.page_description_create')}
            />

            {/*
             * Rappel du nom de l'élève, visible à chaque étape (saisie initiale
             * comprise, via `watch`) — `sticky` plutôt que `fixed` : le défilement
             * se fait dans <main> (overflow-y-auto), pas dans la fenêtre, donc
             * `sticky` s'accroche naturellement au haut de cette zone sans calcul
             * manuel de décalage.
             */}
            <div className="sticky top-0 z-20 mt-4 rounded-xl border border-navy-100 bg-white/95 px-4 py-2.5 shadow-soft backdrop-blur-sm">
                <p className="text-[0.6875rem] font-semibold uppercase tracking-wide text-navy-400">
                    {t('eleves.inscription.eleve_en_cours')}
                </p>
                <p className="truncate text-sm font-bold text-navy-900">
                    {watch('nom_complet')?.trim() || t('eleves.inscription.nouvel_eleve')}
                </p>
            </div>

            {isLoading && eleveId ? (
                <div className="mt-6"><Spinner /></div>
            ) : (
                <div className="mt-6">
                    <form onSubmit={handleSubmit(onSubmit)}>
                        <StepForm
                            steps={steps}
                            currentStep={currentStep}
                            onStepChange={setCurrentStep}
                            isLastStep={currentStep === steps.length - 1}
                            isSubmitting={submitting}
                            onSubmit={handleSubmit(onSubmit)}
                            onCancel={() => navigate('/eleves')}
                            onNext={handleNext}
                            showSteps={true}
                            wide
                        >
                            {/* Étape 1: Identité */}
                            {steps[currentStep]?.id === 'identite' && (
                                <div className="space-y-4">
                                    <h3 className="text-lg font-semibold text-navy-900 mb-4">{t('eleves.inscription.identite_title')}</h3>
                                    <Input
                                        label={t('eleves.nom_complet')}
                                        error={errors.nom_complet?.message}
                                        {...register('nom_complet', { required: t('eleves.inscription.nom_complet_required') })}
                                        placeholder={t('eleves.inscription.nom_complet_placeholder')}
                                    />
                                    {matriculeNationalDisponible && (
                                        <div className="space-y-2">
                                            <div className="flex items-end gap-2">
                                                <div className="flex-1">
                                                    <Input
                                                        label={t('eleves.matricule_national')}
                                                        placeholder={t('eleves.matricule_national_placeholder')}
                                                        {...register('matricule_national')}
                                                    />
                                                </div>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    size="md"
                                                    onClick={rechercherMatriculeNationalActuel}
                                                    disabled={matriculeNationalRechercheEnCours}
                                                    className="shrink-0"
                                                >
                                                    {matriculeNationalRechercheEnCours ? t('common.loading') : t('eleves.matricule_national_rechercher')}
                                                </Button>
                                            </div>

                                            {matriculeNationalErreur && (
                                                <p className="text-xs font-medium text-red-500">{matriculeNationalErreur}</p>
                                            )}

                                            {matriculeNationalResultats.length > 0 && (
                                                <div className="rounded-xl border border-navy-200 bg-cream-50 p-3">
                                                    <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-navy-500">
                                                        {t('eleves.matricule_national_resultats')}
                                                    </p>
                                                    <div className="space-y-2">
                                                        {matriculeNationalResultats.map((resultat, index) => (
                                                            <button
                                                                type="button"
                                                                key={`${resultat.matricule_national ?? 'sans-matricule'}-${index}`}
                                                                onClick={() => appliquerMatriculeNational(resultat)}
                                                                className="flex w-full items-start justify-between gap-3 rounded-lg border border-navy-200 bg-white px-3 py-2 text-left transition-colors hover:border-navy-300 hover:bg-cream-100"
                                                            >
                                                                <div className="min-w-0">
                                                                    <div className="font-medium text-navy-900">{resultat.fullname || resultat.etablissement || t('eleves.matricule_national_resultat')}</div>
                                                                    <div className="mt-1 text-xs text-navy-500">
                                                                        {resultat.classe && <span>{resultat.classe}</span>}
                                                                        {resultat.date_naissance && <span className="ml-2">{resultat.date_naissance}</span>}
                                                                        {resultat.sexe && <span className="ml-2">{resultat.sexe}</span>}
                                                                    </div>
                                                                </div>
                                                                <span className="rounded-lg bg-navy-100 px-2 py-1 text-[0.6875rem] font-semibold text-navy-700">
                                                                    {resultat.matricule_national || '—'}
                                                                </span>
                                                            </button>
                                                        ))}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <Select
                                            label={t('eleves.sexe')}
                                            error={errors.sexe?.message}
                                            {...register('sexe', { required: t('eleves.inscription.sexe_required') })}
                                        >
                                            <option value="">{t('eleves.inscription.select_placeholder')}</option>
                                            <option value="F">{t('eleves.feminin')}</option>
                                            <option value="M">{t('eleves.masculin')}</option>
                                        </Select>
                                        <Input
                                            label={t('eleves.date_naissance')}
                                            type="date"
                                            {...register('date_naissance')}
                                            error={errors.date_naissance?.message}
                                        />
                                    </div>
                                    <ValeurSuggereeInput
                                        name="lieu_naissance"
                                        champApi="eleves.lieu_naissance"
                                        label={t('eleves.inscription.lieu_naissance_placeholder')}
                                        placeholder={t('eleves.inscription.lieu_naissance_placeholder')}
                                        register={register}
                                        setValue={setValue}
                                        watch={watch}
                                        error={errors.lieu_naissance?.message}
                                        t={t}
                                    />
                                    <Input
                                        label={t('eleves.inscription.numero_acte_naissance')}
                                        placeholder={t('eleves.inscription.numero_acte_naissance')}
                                        {...register('numero_acte_naissance')}
                                        error={errors.numero_acte_naissance?.message}
                                    />
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <Input
                                            label={t('eleves.inscription.ecole_precedente')}
                                            placeholder={t('eleves.inscription.ecole_precedente_placeholder')}
                                            {...register('ecole_precedente')}
                                            error={errors.ecole_precedente?.message}
                                        />
                                        <Input
                                            label={t('eleves.inscription.lieu_ecole_precedente')}
                                            placeholder={t('eleves.inscription.lieu_ecole_precedente_placeholder')}
                                            {...register('lieu_ecole_precedente')}
                                            error={errors.lieu_ecole_precedente?.message}
                                        />
                                    </div>
                                    {watch('ecole_precedente') && (
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <Input
                                                label={t('eleves.inscription.moyenne_entree')}
                                                type="number"
                                                step="0.01"
                                                min={0}
                                                max={20}
                                                placeholder={t('eleves.inscription.moyenne_entree_placeholder')}
                                                {...register('moyenne_entree', { valueAsNumber: true })}
                                                error={errors.moyenne_entree?.message}
                                            />
                                            <Input
                                                label={t('eleves.inscription.rang_entree')}
                                                placeholder={t('eleves.inscription.rang_entree_placeholder')}
                                                {...register('rang_entree')}
                                                error={errors.rang_entree?.message}
                                            />
                                        </div>
                                    )}
                                    <ValeurSuggereeInput
                                        name="adresse"
                                        champApi="eleves.adresse"
                                        label={t('eleves.inscription.adresse')}
                                        placeholder={t('eleves.inscription.adresse_placeholder')}
                                        register={register}
                                        setValue={setValue}
                                        watch={watch}
                                        error={errors.adresse?.message}
                                        t={t}
                                    />
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <Select
                                            label={t('eleves.inscription.refugie')}
                                            {...register('refugie')}
                                            error={errors.refugie?.message}
                                        >
                                            <option value="">{t('eleves.inscription.non_applicable_placeholder')}</option>
                                            <option value="Oui">{t('eleves.inscription.oui')}</option>
                                            <option value="Non">{t('eleves.inscription.non')}</option>
                                        </Select>
                                        <Select
                                            label={t('eleves.inscription.deplace_interne')}
                                            {...register('deplace_interne')}
                                            error={errors.deplace_interne?.message}
                                        >
                                            <option value="">{t('eleves.inscription.non_applicable_placeholder')}</option>
                                            <option value="Oui">{t('eleves.inscription.oui')}</option>
                                            <option value="Non">{t('eleves.inscription.non')}</option>
                                        </Select>
                                        <Select
                                            label={t('eleves.inscription.bororo')}
                                            {...register('bororo')}
                                            error={errors.bororo?.message}
                                        >
                                            <option value="">{t('eleves.inscription.non_applicable_placeholder')}</option>
                                            <option value="Oui">{t('eleves.inscription.oui')}</option>
                                            <option value="Non">{t('eleves.inscription.non')}</option>
                                        </Select>
                                        <Select
                                            label={t('eleves.inscription.baka')}
                                            {...register('baka')}
                                            error={errors.baka?.message}
                                        >
                                            <option value="">{t('eleves.inscription.non_applicable_placeholder')}</option>
                                            <option value="Oui">{t('eleves.inscription.oui')}</option>
                                            <option value="Non">{t('eleves.inscription.non')}</option>
                                        </Select>
                                    </div>
                                </div>
                            )}

                            {/* Étape 2: Scolarité */}
                            {steps[currentStep]?.id === 'scolarite' && (
                                <div className="space-y-4">
                                    <h3 className="text-lg font-semibold text-navy-900 mb-4">{t('eleves.inscription.scolarite_title')}</h3>
                                    <ClasseNiveauPicker
                                        niveaux={niveaux}
                                        classes={classes}
                                        niveauId={niveauId}
                                        onChangeNiveauId={(val) => {
                                            setNiveauId(val)
                                            setValue('classe_id', undefined, { shouldDirty: true })
                                        }}
                                        classeId={classeIdSelectionnee}
                                        onChangeClasseId={(id) => setValue('classe_id', id, { shouldDirty: true })}
                                        hint={t('eleves.inscription.classe_hint')}
                                        niveauLabel={t('eleves.inscription.niveau_label')}
                                        niveauPlaceholder={t('eleves.inscription.select_niveau_placeholder')}
                                        aucuneClasseLabel={t('eleves.inscription.niveau_aucune_classe')}
                                        classeUniqueLabel={t('eleves.inscription.niveau_classe_unique')}
                                        effectifsTitle={t('eleves.inscription.effectifs_niveau_title')}
                                        effectifsHint={t('eleves.inscription.effectifs_niveau_hint')}
                                    />
                                </div>
                            )}

                            {/* Étape facultative : Paiement — n'apparaît que si un tarif existe déjà pour la classe choisie. Même formulaire que la caisse (EncaissementPage) : totaux réels, répartition par rubrique. */}
                            {steps[currentStep]?.id === 'paiement' && dossier && (
                                <div className="space-y-4">
                                    <h3 className="text-lg font-semibold text-navy-900 mb-4">{t('eleves.inscription.paiement_title')}</h3>

                                    <dl className="grid grid-cols-3 gap-2 rounded-xl bg-cream-100 p-3 text-center">
                                        {[
                                            [t('eleves.inscription.paiement_total_du'), francs(dossier.total_du), 'text-navy-700'],
                                            [t('eleves.inscription.paiement_deja_verse'), francs(dossier.total_paye), 'text-green-600'],
                                            [t('eleves.inscription.paiement_dette_anterieure'), francs(dossier.dette_anterieure_restante), 'text-red-500'],
                                            [t('eleves.inscription.paiement_reste_scolarite'), francs(dossier.reste_scolarite_a_payer), 'text-red-500'],
                                        ].map(([libelle, valeur, couleur]) => (
                                            <div key={libelle}>
                                                <dt className="text-[0.6875rem] uppercase tracking-wide text-navy-400">{libelle}</dt>
                                                <dd className={`text-sm font-bold tabular-nums ${couleur}`}>{valeur}</dd>
                                            </div>
                                        ))}
                                    </dl>

                                    <Controller
                                        name="paiement_montant"
                                        control={control}
                                        render={({ field }) => (
                                            <MontantInput
                                                label={t('eleves.inscription.paiement_montant_label')}
                                                placeholder={t('eleves.inscription.paiement_montant_placeholder')}
                                                error={errors.paiement_montant?.message}
                                                value={field.value}
                                                onChange={field.onChange}
                                                onBlur={field.onBlur}
                                            />
                                        )}
                                    />

                                    {montantPaiement > 0 && (
                                        <p className="-mt-2 text-xs text-navy-500">
                                            {resteApresPaiement > 0 ? (
                                                <>{t('eleves.inscription.paiement_reste_apres')} <span className="font-semibold">{francs(resteApresPaiement)}</span></>
                                            ) : resteApresPaiement === 0 ? (
                                                <span className="font-semibold text-green-600">{t('eleves.inscription.paiement_solde')}</span>
                                            ) : (
                                                <span className="font-semibold text-blue-600">
                                                    {t('eleves.inscription.paiement_avance', { montant: francs(-resteApresPaiement) })}
                                                </span>
                                            )}
                                        </p>
                                    )}

                                    {rubriques.length > 0 && (
                                        <div className="flex flex-col gap-2">
                                            <span className="text-xs font-semibold uppercase tracking-wide text-navy-500">
                                                {t('eleves.inscription.paiement_repartition_titre')}
                                            </span>

                                            <div className="overflow-x-auto rounded-xl border border-navy-100">
                                                <table className="w-full min-w-[27.5rem] text-xs">
                                                    <thead className="bg-cream-50 text-[0.625rem] font-semibold uppercase tracking-wide text-navy-400">
                                                        <tr>
                                                            <th className="px-2.5 py-2 text-left">{t('eleves.inscription.paiement_rubrique')}</th>
                                                            <th className="px-2.5 py-2 text-right">{t('eleves.inscription.paiement_paye')}</th>
                                                            <th className="px-2.5 py-2 text-right">{t('eleves.inscription.paiement_reste')}</th>
                                                            <th className="px-2.5 py-2 text-right">{t('eleves.inscription.paiement_montant_alloue')}</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-navy-50">
                                                        {rubriques.map((r, i) => (
                                                            <tr key={`${r.cle}:${r.dossier_frais_annexe_id ?? ''}`}>
                                                                <td className="px-2.5 py-1.5 font-medium text-navy-800">{r.libelle}</td>
                                                                <td className="px-2.5 py-1.5 text-right tabular-nums text-green-600">{francs(r.montant_paye)}</td>
                                                                <td className="px-2.5 py-1.5 text-right tabular-nums text-red-500">{francs(r.reste)}</td>
                                                                <td className="px-2.5 py-1.5 text-right">
                                                                    <MontantAlloueInput
                                                                        valeur={allocations[i] ?? 0}
                                                                        onChange={(v) => {
                                                                            setAllocationsModifiees(true)
                                                                            setAllocations((a) => {
                                                                                const suivant = [...a]
                                                                                suivant[i] = v
                                                                                return suivant
                                                                            })
                                                                        }}
                                                                    />
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                    <tfoot>
                                                        <tr className="border-t border-navy-100 bg-cream-50/70 font-semibold">
                                                            <td className="px-2.5 py-1.5 text-navy-700">{t('eleves.inscription.paiement_total_alloue')}</td>
                                                            <td />
                                                            <td />
                                                            <td className={`px-2.5 py-1.5 text-right tabular-nums ${totalAlloue === montantPaiement ? 'text-green-600' : 'text-red-500'}`}>
                                                                {francs(totalAlloue)}
                                                            </td>
                                                        </tr>
                                                    </tfoot>
                                                </table>
                                            </div>

                                            {totalAlloue !== montantPaiement && montantPaiement > 0 && (
                                                <p className="text-xs font-semibold text-red-500">
                                                    {t('eleves.inscription.paiement_repartition_erreur', { alloue: francs(totalAlloue), montant: francs(montantPaiement) })}
                                                </p>
                                            )}
                                        </div>
                                    )}

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <Select label={t('eleves.inscription.paiement_mode_label')} {...register('paiement_mode')}>
                                            {MODES.map((m) => (
                                                <option key={m.valeur} value={m.valeur}>
                                                    {m.libelle}
                                                </option>
                                            ))}
                                        </Select>
                                        <Input
                                            label={t('eleves.inscription.paiement_date_label')}
                                            type="date"
                                            {...register('paiement_date')}
                                        />
                                    </div>
                                    <Input
                                        label={t('eleves.inscription.paiement_reference_label')}
                                        placeholder={t('eleves.inscription.paiement_facultatif')}
                                        {...register('paiement_reference')}
                                    />
                                    <Input
                                        label={t('eleves.inscription.paiement_note_label')}
                                        placeholder={t('eleves.inscription.paiement_facultatif')}
                                        {...register('paiement_note')}
                                    />
                                    <p className="flex items-start gap-2 rounded-xl bg-cream-100 px-3 py-2 text-xs text-navy-500">
                                        <Receipt className="mt-0.5 h-3.5 w-3.5 flex-none" />
                                        {montantPaiement > 0 ? t('eleves.inscription.paiement_recu_hint') : t('eleves.inscription.paiement_skip_hint')}
                                    </p>
                                </div>
                            )}

                            {/* Étape 3: Tuteurs/Parents */}
                            {steps[currentStep]?.id === 'tuteurs' && (
                                <div className="space-y-4">
                                    <div className="flex items-center justify-between mb-4">
                                        <h3 className="text-lg font-semibold text-navy-900">{t('eleves.inscription.tuteurs_title')}</h3>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                append({ nom_complet: '', telephones: telephonesParDefaut(), lien_parente: '', is_principal: fields.length === 0 })
                                            }
                                            className="inline-flex items-center gap-2 px-3 py-2 text-sm font-semibold text-navy-600 hover:text-navy-800 hover:bg-navy-50 rounded-lg transition-colors"
                                        >
                                            <Plus className="h-4 w-4" />
                                            {t('eleves.inscription.ajouter_tuteur')}
                                        </button>
                                    </div>

                                    {eleve && eleve.tuteurs.length > 0 && fields.length === 0 && (
                                        <div className="p-3 bg-amber-50 border border-amber-200 rounded-lg mb-4">
                                            <p className="text-sm text-amber-800">
                                                {t('eleves.inscription.tuteurs_actuels', { noms: eleve.tuteurs.map((tut) => tut.nom_complet).join(', ') })}
                                            </p>
                                            <p className="text-xs text-amber-700 mt-1">{t('eleves.inscription.tuteurs_remplacement_hint')}</p>
                                        </div>
                                    )}

                                    {fields.length === 0 ? (
                                        <div className="p-6 text-center border-2 border-dashed border-navy-200 rounded-lg">
                                            <p className="text-navy-400 text-sm">{t('eleves.inscription.aucun_tuteur')}</p>
                                        </div>
                                    ) : (
                                        <div className="space-y-4">
                                            {fields.map((field, index) => (
                                                <Card key={field.id} className="p-4 bg-cream-50">
                                                    <div className="grid grid-cols-1 gap-3">
                                                        <TuteurNomAutocomplete
                                                            index={index}
                                                            register={register}
                                                            setValue={setValue}
                                                            watch={watch}
                                                            error={errors.tuteurs?.[index]?.nom_complet?.message}
                                                            t={t}
                                                        />

                                                        <Select
                                                            label={t('eleves.inscription.lien_parente')}
                                                            {...register(`tuteurs.${index}.lien_parente` as const, { required: t('eleves.inscription.lien_parente_required') })}
                                                            error={errors.tuteurs?.[index]?.lien_parente?.message}
                                                        >
                                                            <option value="">{t('eleves.inscription.select_placeholder')}</option>
                                                            {LIEN_PARENTE_OPTIONS.map((opt) => (
                                                                <option key={opt.value} value={opt.value}>
                                                                    {opt.label}
                                                                </option>
                                                            ))}
                                                        </Select>
                                                        {tuteurs?.[index]?.lien_parente === 'autre' && (
                                                            <Input
                                                                label={t('eleves.inscription.preciser_lien')}
                                                                placeholder={t('eleves.inscription.preciser_lien_placeholder')}
                                                                {...register(`tuteurs.${index}.lien_parente_autre` as const, { required: t('eleves.inscription.preciser_lien_required') })}
                                                                error={errors.tuteurs?.[index]?.lien_parente_autre?.message}
                                                            />
                                                        )}

                                                        <TuteurTelephonesFields
                                                            control={control}
                                                            index={index}
                                                            register={register}
                                                            setValue={setValue}
                                                            errors={errors}
                                                            t={t}
                                                        />

                                                        <ValeurSuggereeInput
                                                            name={`tuteurs.${index}.profession`}
                                                            champApi="tuteurs.profession"
                                                            label={t('eleves.inscription.profession')}
                                                            placeholder={t('eleves.inscription.profession')}
                                                            register={register}
                                                            setValue={setValue}
                                                            watch={watch}
                                                            error={errors.tuteurs?.[index]?.profession?.message}
                                                            t={t}
                                                        />

                                                        <div className="flex items-center justify-between pt-2 border-t border-navy-100">
                                                            <label className="flex items-center gap-2 text-sm">
                                                                <input
                                                                    type="checkbox"
                                                                    {...register(`tuteurs.${index}.is_principal` as const)}
                                                                    className="rounded border-navy-300"
                                                                />
                                                                <span className="text-navy-700">{t('eleves.inscription.tuteur_principal')}</span>
                                                            </label>
                                                            <button
                                                                type="button"
                                                                onClick={() => remove(index)}
                                                                className="rounded-lg p-2 text-navy-400 hover:bg-red-100 hover:text-red-500 transition-colors"
                                                                title={t('eleves.inscription.supprimer_tuteur')}
                                                            >
                                                                <Trash2 className="h-4 w-4" />
                                                            </button>
                                                        </div>
                                                    </div>
                                                </Card>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Étape 4: Confirmation */}
                            {steps[currentStep]?.id === 'confirmation' && (
                                <div className="space-y-6">
                                    <h3 className="text-lg font-semibold text-navy-900">{t('eleves.inscription.confirmation_title')}</h3>

                                    {serverError && (
                                        <div className="p-4 bg-red-50 border border-red-200 rounded-lg">
                                            <p className="text-sm text-red-700">{serverError}</p>
                                        </div>
                                    )}

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <Card className="p-4 bg-cream-50">
                                            <h4 className="text-sm font-semibold text-navy-700 mb-3">{t('eleves.inscription.confirmation_identite_title')}</h4>
                                            <div className="space-y-2 text-sm">
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_nom_complet')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('nom_complet')}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_sexe')}: </span>
                                                    <span className="font-medium text-navy-900">
                                                        {watch('sexe') === 'M' ? t('eleves.masculin') : watch('sexe') === 'F' ? t('eleves.feminin') : '—'}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_naissance')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('date_naissance') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_lieu_naissance')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('lieu_naissance') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_acte_naissance')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('numero_acte_naissance') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_adresse')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('adresse') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_refugie')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('refugie') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_deplace_interne')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('deplace_interne') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_bororo')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('bororo') || '—'}</span>
                                                </div>
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_baka')}: </span>
                                                    <span className="font-medium text-navy-900">{watch('baka') || '—'}</span>
                                                </div>
                                            </div>
                                        </Card>

                                        <Card className="p-4 bg-cream-50">
                                            <h4 className="text-sm font-semibold text-navy-700 mb-3">{t('eleves.inscription.confirmation_scolarite_title')}</h4>
                                            <div className="space-y-2 text-sm">
                                                <div>
                                                    <span className="text-navy-400">{t('eleves.inscription.champ_classe')}: </span>
                                                    <span className="font-medium text-navy-900">
                                                        {watch('classe_id')
                                                            ? classes?.find((c) => c.id === Number(watch('classe_id')))?.nom || '—'
                                                            : '—'}
                                                    </span>
                                                </div>
                                                {etapePaiementDisponible && (
                                                    <div>
                                                        <span className="text-navy-400">{t('eleves.inscription.champ_paiement')}: </span>
                                                        <span className="font-medium text-navy-900">
                                                            {Number(watch('paiement_montant')) > 0
                                                                ? francs(Number(watch('paiement_montant')))
                                                                : t('eleves.inscription.paiement_aucun')}
                                                        </span>
                                                    </div>
                                                )}
                                            </div>
                                        </Card>
                                    </div>

                                    {fields.length > 0 && (
                                        <Card className="p-4 bg-cream-50">
                                            <h4 className="text-sm font-semibold text-navy-700 mb-3">{t('eleves.inscription.confirmation_tuteurs_title')}</h4>
                                            <div className="space-y-3">
                                                {fields.map((field, index) => (
                                                    <div key={field.id} className="text-sm border-t border-navy-100 pt-3 first:border-t-0 first:pt-0">
                                                        <div className="font-medium text-navy-900">
                                                            {watch(`tuteurs.${index}.nom_complet`)}
                                                            {watch(`tuteurs.${index}.is_principal`) && (
                                                                <span className="ml-2 text-xs bg-gold-100 text-gold-700 px-2 py-1 rounded-full font-semibold">
                                                                    {t('eleves.principal')}
                                                                </span>
                                                            )}
                                                        </div>
                                                        <div className="text-navy-600 text-xs mt-1">
                                                            {watch(`tuteurs.${index}.lien_parente`) === 'autre'
                                                                ? t('eleves.inscription.lien_autre_valeur', { valeur: watch(`tuteurs.${index}.lien_parente_autre`) })
                                                                : LIEN_PARENTE_OPTIONS.find((o) => o.value === watch(`tuteurs.${index}.lien_parente`))
                                                                    ?.label || '—'}
                                                        </div>
                                                        {watch(`tuteurs.${index}.profession`) && (
                                                            <div className="text-navy-600 text-xs">
                                                                {watch(`tuteurs.${index}.profession`)}
                                                            </div>
                                                        )}
                                                        {(watch(`tuteurs.${index}.telephones`) ?? []).filter((tel) => tel.numero.trim() !== '').length > 0 && (
                                                            <div className="mt-1 flex flex-wrap gap-x-2 gap-y-0.5 text-navy-600 text-xs">
                                                                {(watch(`tuteurs.${index}.telephones`) ?? [])
                                                                    .filter((tel) => tel.numero.trim() !== '')
                                                                    .map((tel, i) => (
                                                                        <span key={i}>
                                                                            {tel.numero}
                                                                            {tel.is_principal && <span className="text-gold-500"> ★</span>}
                                                                        </span>
                                                                    ))}
                                                            </div>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        </Card>
                                    )}

                                    <div className="p-4 bg-green-50 border border-green-200 rounded-lg">
                                        <p className="text-sm text-green-800">{t('eleves.inscription.confirmation_footer')}</p>
                                    </div>
                                </div>
                            )}
                        </StepForm>
                    </form>
                </div>
            )}
        </div>
    )
}

/** Montant alloué à une rubrique dans le tableau de répartition : milliers groupés, en composant à part pour que chaque ligne porte son propre état de saisie. */
function MontantAlloueInput({ valeur, onChange }: { valeur: number; onChange: (valeur: number) => void }) {
    const champ = useMontantSaisie(valeur, onChange)
    return (
        <input
            {...champ}
            className="w-24 rounded-lg border border-navy-200 px-1.5 py-1 text-right text-xs tabular-nums shadow-soft focus:border-navy-400 focus:outline-none focus:ring-2 focus:ring-navy-100"
        />
    )
}

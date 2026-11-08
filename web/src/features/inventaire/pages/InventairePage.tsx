import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { Barcode, Boxes, Camera, Check, Package, Pencil, Plus, Printer, Trash2, Wallet, X } from 'lucide-react'
import {
  creerArticle,
  fetchDemandesArticles,
  fetchInventaire,
  genererCodeBarre,
  modifierArticle,
  ouvrirEtiquettes,
  rejeterDemandeArticle,
  supprimerArticle,
  validerDemandeArticle,
  type ArticleInventaire,
  type ArticleInventairePayload,
  type CategorieArticle,
  type DemandeArticleInventaire,
  type EtatArticle,
  type StatutDemandeArticle,
} from '@/features/inventaire/api'
import { francs } from '@/features/finance/api'
import { fetchSchools } from '@/features/classes/api'
import { useAuthStore } from '@/shared/store/authStore'
import { Badge } from '@/shared/ui/Badge'
import { Button } from '@/shared/ui/Button'
import { Card, StatCard } from '@/shared/ui/Card'
import { PageHeader } from '@/shared/ui/PageHeader'
import { ImportExportBar } from '@/shared/ui/ImportExportBar'
import { DataTable, type Colonne } from '@/shared/ui/DataTable'
import { Input, MontantInput, Select, Textarea } from '@/shared/ui/Field'
import { EmptyState, Spinner } from '@/shared/ui/Feedback'
import { Tabs } from '@/shared/ui/Tabs'
import { Modal } from '@/shared/ui/Modal'
import { BarcodeScannerModal } from '@/shared/ui/BarcodeScannerModal'
import { confirmerSuppression, erreur, succes } from '@/shared/lib/alertes'
import { triEcoleSousSystemeNiveauClasse } from '@/shared/lib/triHierarchique'
import type { ApiError } from '@/shared/types/api'

const TONE_DEMANDE: Record<StatutDemandeArticle, 'green' | 'gold' | 'red'> = {
  en_attente: 'gold',
  validee: 'green',
  rejetee: 'red',
}
const LIBELLES_DEMANDE: Record<StatutDemandeArticle, string> = {
  en_attente: 'En attente',
  validee: 'Validée',
  rejetee: 'Rejetée',
}

/*
 * Valeur du choix « toutes les écoles » dans le sélecteur d'établissement.
 * Une chaîne, jamais un identifiant : aucune école ne peut la prendre.
 */
const TOUTES_ECOLES = 'toutes'

const CATEGORIES: CategorieArticle[] = ['mobilier', 'informatique', 'pedagogique', 'sport', 'medical', 'autre']
const ETATS: EtatArticle[] = ['bon', 'moyen', 'mauvais', 'hors_service']

const TONE_ETAT: Record<EtatArticle, 'green' | 'gold' | 'red' | 'neutral'> = {
  bon: 'green',
  moyen: 'gold',
  mauvais: 'red',
  hors_service: 'neutral',
}

export function InventairePage() {
  const { t } = useTranslation()
  const can = useAuthStore((s) => s.can)
  const canAny = useAuthStore((s) => s.canAny)
  const queryClient = useQueryClient()
  const [categorie, setCategorie] = useState<CategorieArticle | ''>('')
  const [etat, setEtat] = useState<EtatArticle | ''>('')
  const [terme, setTerme] = useState('')
  const [page, setPage] = useState(1)
  const [showForm, setShowForm] = useState(false)
  const [articleEnEdition, setArticleEnEdition] = useState<ArticleInventaire | null>(null)
  const [onglet, setOnglet] = useState<'inventaire' | 'demandes'>('inventaire')
  // Étiqueter se fait par lot : un carton de cahiers, c'est une planche
  // entière, pas un aller-retour par article.
  const [selection, setSelection] = useState<Set<number>>(new Set())
  const [impressionEnCours, setImpressionEnCours] = useState(false)

  const { data, isLoading } = useQuery({
    queryKey: ['inventaire', categorie, etat, terme, page],
    queryFn: () => fetchInventaire({ categorie: categorie || undefined, etat: etat || undefined, search: terme || undefined, page }),
  })

  // Compteur de l'onglet. Même clé que la liste filtrée sur « en attente » :
  // React Query mutualise la requête au lieu d'en lancer une seconde.
  const { data: demandesEnAttente } = useQuery({
    queryKey: ['demandes-articles-inventaire', 'en_attente'],
    queryFn: () => fetchDemandesArticles('en_attente'),
    enabled: can('demandes_articles.view'),
  })

  // Un nouveau filtre repart de la première page.
  const filtrer = <T,>(setter: (v: T) => void) => (v: T) => {
    setter(v)
    setPage(1)
  }

  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['inventaire'] })

  const basculerSelection = (id: number) => {
    setSelection((actuelle) => {
      const suivante = new Set(actuelle)

      if (suivante.has(id)) {
        suivante.delete(id)
      } else {
        suivante.add(id)
      }

      return suivante
    })
  }

  const articles = data?.articles ?? []
  const toutSelectionne = articles.length > 0 && articles.every((a) => selection.has(a.id))
  const selectionPartielle = !toutSelectionne && articles.some((a) => selection.has(a.id))

  const basculerToutSelectionner = () => {
    setSelection(toutSelectionne ? new Set() : new Set(articles.map((a) => a.id)))
  }

  const imprimerEtiquettes = async (ids: number[]) => {
    if (ids.length === 0) return

    setImpressionEnCours(true)
    try {
      await ouvrirEtiquettes(ids)
      // L'impression attribue leur code aux articles qui n'en avaient pas.
      invalidate()
    } catch (err) {
      erreur((err as ApiError).message)
    } finally {
      setImpressionEnCours(false)
    }
  }

  const triArticles = triEcoleSousSystemeNiveauClasse<ArticleInventaire>({
    ecole: (a) => a.school?.name,
  })

  const colonnes: Colonne<ArticleInventaire>[] = [
    ...(can('inventaire.etiquettes')
      ? [
        {
          cle: 'selection',
          entete: (
            <input
              type="checkbox"
              checked={toutSelectionne}
              ref={(el) => {
                if (el) el.indeterminate = selectionPartielle
              }}
              onChange={basculerToutSelectionner}
              className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
            />
          ),
          cellule: (a: ArticleInventaire) => (
            <input
              type="checkbox"
              checked={selection.has(a.id)}
              onChange={() => basculerSelection(a.id)}
              className="h-4 w-4 rounded border-navy-300 text-gold-600 focus:ring-gold-500"
            />
          ),
        } satisfies Colonne<ArticleInventaire>,
      ]
      : []),
    {
      cle: 'nom',
      entete: t('inventaire.article_col'),
      valeur: (a) => a.nom,
      cellule: (a) => <span className="font-semibold text-navy-900">{a.nom}</span>,
    },
    {
      cle: 'code_barre',
      entete: t('inventaire.code_barre_col'),
      valeur: (a) => a.code_barre,
      cellule: (a) =>
        a.code_barre ? (
          <span className="font-mono text-[0.6875rem] text-navy-500">{a.code_barre}</span>
        ) : (
          <span className="text-xs text-navy-300">—</span>
        ),
      masquerMobile: true,
    },
    {
      cle: 'categorie',
      entete: t('inventaire.categorie_col'),
      valeur: (a) => t(`inventaire.categorie_${a.categorie}`),
      cellule: (a) => t(`inventaire.categorie_${a.categorie}`),
    },
    {
      cle: 'quantite',
      entete: t('inventaire.quantite_col'),
      valeur: (a) => a.quantite,
      cellule: (a) => <span className="tabular-nums">{a.quantite}</span>,
    },
    {
      cle: 'etat',
      entete: t('inventaire.etat_col'),
      valeur: (a) => a.etat,
      cellule: (a) => <Badge tone={TONE_ETAT[a.etat]}>{t(`inventaire.etat_${a.etat}`)}</Badge>,
    },
    {
      cle: 'localisation',
      entete: t('inventaire.localisation_col'),
      valeur: (a) => a.localisation,
      cellule: (a) => a.localisation ?? '—',
      masquerMobile: true,
    },
    {
      cle: 'school',
      entete: t('classes.ecole'),
      valeur: (a) => a.school?.name ?? t('inventaire.toutes_ecoles'),
      // Sans école, l'article est partagé par tout le complexe : le dire, plutôt
      // qu'un tiret qu'on lirait comme une donnée manquante.
      cellule: (a) =>
        a.school ? (
          <span className="text-navy-600">{a.school.name}</span>
        ) : (
          <span className="font-medium text-gold-600">{t('inventaire.toutes_ecoles')}</span>
        ),
      masquerMobile: true,
    },
    {
      cle: 'prix_vente',
      entete: t('inventaire.prix_vente_col'),
      valeur: (a) => a.prix_vente,
      cellule: (a) =>
        a.prix_vente === null ? (
          <span className="text-xs text-navy-300">{t('inventaire.hors_vente')}</span>
        ) : (
          <span className="font-semibold tabular-nums text-gold-600">{francs(a.prix_vente)}</span>
        ),
    },
    {
      cle: 'valeur',
      entete: t('inventaire.valeur_totale_col'),
      valeur: (a) => a.valeur_totale,
      cellule: (a) => (a.valeur_totale > 0 ? <span className="tabular-nums">{francs(a.valeur_totale)}</span> : '—'),
      masquerMobile: true,
    },
    ...(canAny('inventaire.etiquettes|inventaire.update|inventaire.delete')
      ? [
        {
          cle: 'actions',
          entete: t('common.actions'),
          cellule: (a: ArticleInventaire) => (
            <div className="flex items-center gap-1">
              {can('inventaire.etiquettes') && (
                <button
                  title={a.code_barre ? t('inventaire.code_barre_deja') : t('inventaire.generer_code_barre')}
                  disabled={a.code_barre !== null}
                  onClick={async () => {
                    try {
                      const misAJour = await genererCodeBarre(a.id)
                      invalidate()
                      succes(t('inventaire.code_barre_genere', { code: misAJour.code_barre }))
                    } catch (err) {
                      erreur((err as ApiError).message)
                    }
                  }}
                  className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700 disabled:cursor-not-allowed disabled:opacity-30 disabled:hover:bg-transparent"
                >
                  <Barcode className="h-4 w-4" />
                </button>
              )}
              {can('inventaire.etiquettes') && (
                <button
                  title={t('inventaire.imprimer_etiquette')}
                  disabled={impressionEnCours}
                  onClick={() => imprimerEtiquettes([a.id])}
                  className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700 disabled:opacity-40"
                >
                  <Printer className="h-4 w-4" />
                </button>
              )}
              {can('inventaire.update') && (
                <button
                  title={t('common.edit')}
                  onClick={() => {
                    setArticleEnEdition(a)
                    setShowForm(true)
                  }}
                  className="rounded-lg p-1.5 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700"
                >
                  <Pencil className="h-4 w-4" />
                </button>
              )}
              {can('inventaire.delete') && (
                <button
                  title={t('common.delete')}
                  onClick={async () => {
                    if (!(await confirmerSuppression(a.nom))) return
                    try {
                      await supprimerArticle(a.id)
                      invalidate()
                      succes(t('inventaire.deleted'))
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
        } satisfies Colonne<ArticleInventaire>,
      ]
      : []),
  ]

  return (
    <div className="flex flex-col gap-5">
      <PageHeader
        titre={t('inventaire.title')}
        sousTitre={t('inventaire.subtitle')}
        icon={Boxes}
        actions={
          canAny('inventaire.create|inventaire.import|inventaire.etiquettes') && (
            <>
              <ImportExportBar
                titreImport={t('inventaire.title')}
                importUrl="/inventaire/import"
                peutImporter={can('inventaire.import')}
                exportUrl="/inventaire/export"
                modeleUrl="/inventaire/modele"
                colonnes={['Article', 'Catégorie', 'Quantité', 'État', 'Valeur unitaire']}
                nomFichier="inventaire"
                onImported={invalidate}
              />
              {selection.size > 0 && can('inventaire.etiquettes') && (
                <Button
                  variant="secondary"
                  disabled={impressionEnCours}
                  onClick={() => imprimerEtiquettes(Array.from(selection))}
                >
                  <Printer className="h-4 w-4" />
                  {t('inventaire.imprimer_selection', { count: selection.size })}
                </Button>
              )}
              {can('inventaire.create') && (
                <Button
                  onClick={() => {
                    setArticleEnEdition(null)
                    setShowForm(true)
                  }}
                >
                  <Plus className="h-4 w-4" />
                  {t('inventaire.add')}
                </Button>
              )}
            </>
          )
        }
      />

      {data && (
        <div className="grid gap-3 sm:grid-cols-3">
          <StatCard label={t('inventaire.stat_articles_distincts')} value={data.stats.effectif_articles} icon={Package} accent="navy" />
          <StatCard label={t('inventaire.stat_quantite_totale')} value={data.stats.quantite_totale} icon={Boxes} accent="gold" />
          <StatCard label={t('inventaire.valeur_totale_col')} value={francs(data.stats.valeur_totale)} icon={Wallet} accent="green" />
        </div>
      )}

      {/* Le matériel signalé par le personnel n'atteint l'inventaire qu'une
          fois validé : deux états de la même matière, deux onglets — même
          patron que la page des avances sur salaire. */}
      {can('demandes_articles.view') && (
        <Tabs
          active={onglet}
          onChange={(cle) => setOnglet(cle as 'inventaire' | 'demandes')}
          tabs={[
            { key: 'inventaire', label: t('inventaire.title') },
            {
              key: 'demandes',
              label: demandesEnAttente?.length ? `Demandes (${demandesEnAttente.length})` : 'Demandes',
            },
          ]}
        />
      )}

      {onglet === 'demandes' && can('demandes_articles.view') ? (
        <DemandesArticlesSection onTraitee={invalidate} />
      ) : isLoading ? (
        <Spinner />
      ) : (
        <DataTable
          colonnes={colonnes}
          lignes={data?.articles ?? []}
          cleLigne={(a) => a.id}
          placeholderRecherche={t('inventaire.search_placeholder')}
          messageVide={t('inventaire.empty')}
          largeurMin={760}
          terme={terme}
          onTermeChange={filtrer(setTerme)}
          triDefaut={triArticles}
          pagination={
            data
              ? {
                page: data.pagination.current_page,
                totalPages: data.pagination.last_page,
                total: data.pagination.total,
                onPageChange: setPage,
              }
              : undefined
          }
          outils={
            <div className="flex flex-wrap gap-2">
              <Select value={categorie} onChange={(e) => filtrer(setCategorie)(e.target.value as CategorieArticle | '')}>
                <option value="">{t('inventaire.all_categories')}</option>
                {CATEGORIES.map((valeur) => (
                  <option key={valeur} value={valeur}>
                    {t(`inventaire.categorie_${valeur}`)}
                  </option>
                ))}
              </Select>
              <Select value={etat} onChange={(e) => filtrer(setEtat)(e.target.value as EtatArticle | '')}>
                <option value="">{t('inventaire.all_etats')}</option>
                {ETATS.map((valeur) => (
                  <option key={valeur} value={valeur}>
                    {t(`inventaire.etat_${valeur}`)}
                  </option>
                ))}
              </Select>
            </div>
          }
        />
      )}

      {showForm && (
        <ArticleFormModal
          article={articleEnEdition}
          onClose={() => setShowForm(false)}
          onSaved={() => {
            setShowForm(false)
            setArticleEnEdition(null)
            invalidate()
          }}
        />
      )}
    </div>
  )
}

function ArticleFormModal({
  article,
  onClose,
  onSaved,
}: {
  article: ArticleInventaire | null
  onClose: () => void
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const [serverError, setServerError] = useState<string | null>(null)
  const [showScanner, setShowScanner] = useState(false)
  // Optionnel : ce sélecteur ne sert qu'à cocher « toutes les écoles ». Un
  // vendeur sans le privilège de consultation des classes doit pouvoir
  // ajouter un article sans essuyer une alerte de permission — le champ
  // disparaît simplement.
  const { data: schools } = useQuery({
    queryKey: ['schools'],
    queryFn: () => fetchSchools({ silent403: true }),
    retry: false,
  })

  const {
    register,
    handleSubmit,
    setValue,
    watch,
    formState: { isSubmitting, errors },
  } = useForm<ArticleInventairePayload>({
    defaultValues: article
      ? {
        nom: article.nom,
        code_barre: article.code_barre ?? '',
        categorie: article.categorie,
        quantite: article.quantite,
        etat: article.etat,
        localisation: article.localisation ?? '',
        valeur_unitaire: article.valeur_unitaire ?? undefined,
        prix_vente: article.prix_vente ?? undefined,
        date_acquisition: article.date_acquisition ?? '',
        notes: article.notes ?? '',
      }
      : { categorie: 'mobilier', quantite: 1, etat: 'bon' },
  })

  const onSubmit = async (values: ArticleInventairePayload) => {
    const toutesEcoles = String(values.school_id) === TOUTES_ECOLES
    setServerError(null)
    const payload: ArticleInventairePayload = {
      ...values,
      // Un code déjà attribué est figé côté serveur ; ici on évite surtout
      // d'envoyer une chaîne vide là où l'API attend `null` ou 13 chiffres.
      code_barre: article?.code_barre ?? (values.code_barre ? values.code_barre.trim() : null),
      quantite: Number(values.quantite),
      valeur_unitaire: values.valeur_unitaire ? Number(values.valeur_unitaire) : null,
      prix_vente: values.prix_vente ? Number(values.prix_vente) : null,
      date_acquisition: values.date_acquisition || null,
      // Le sélecteur d'école porte une valeur sentinelle pour « toutes les
      // écoles » : le backend attend un drapeau, pas un identifiant.
      school_id: toutesEcoles || !values.school_id ? undefined : Number(values.school_id),
      toutes_ecoles: toutesEcoles || undefined,
    }

    try {
      if (article) {
        await modifierArticle(article.id, payload)
        succes(t('inventaire.updated'))
      } else {
        await creerArticle(payload)
        succes(t('inventaire.created'))
      }
      onSaved()
    } catch (err) {
      setServerError((err as ApiError).message)
    }
  }

  return (
    <Modal title={article ? t('inventaire.edit_title') : t('inventaire.add')} onClose={onClose}>
      <form onSubmit={handleSubmit(onSubmit)} className="flex flex-col gap-4">
        {!article && (schools?.length ?? 0) > 1 && (
          <Select
            label={`${t('classes.ecole')} *`}
            error={errors.school_id?.message}
            {...register('school_id', { required: "L'école est requise." })}
          >
            <option value="">—</option>
            <option value={TOUTES_ECOLES}>{t('inventaire.toutes_ecoles')}</option>
            {schools?.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        )}
        <Input
          label={t('inventaire.nom_label')}
          error={errors.nom?.message}
          {...register('nom', { required: t('bus.field_required') as string })}
        />

        {(!article || article.code_barre === null) && (
          <div className="flex flex-col gap-1">
            <Input
              label={t('inventaire.code_barre_label')}
              placeholder={t('inventaire.code_barre_placeholder')}
              icon={Barcode}
              maxLength={13}
              error={errors.code_barre?.message}
              endAdornment={
                <button
                  type="button"
                  title="Scanner le code-barres avec la caméra"
                  onClick={() => setShowScanner(true)}
                  className="rounded-lg p-1 text-navy-400 transition-colors hover:bg-cream-100 hover:text-navy-700"
                >
                  <Camera className="h-4 w-4" />
                </button>
              }
              {...register('code_barre', {
                pattern: { value: /^\d{13}$/, message: t('inventaire.code_barre_format') as string },
              })}
            />
            <p className="text-xs text-navy-400">{t('inventaire.code_barre_aide')}</p>
          </div>
        )}

        {showScanner && (
          <BarcodeScannerModal
            onDetected={(code) => {
              setValue('code_barre', code, { shouldValidate: true, shouldDirty: true })
              setShowScanner(false)
            }}
            onClose={() => setShowScanner(false)}
          />
        )}

        <div className="grid grid-cols-2 gap-3">
          <Select label={t('inventaire.categorie_col')} {...register('categorie', { required: true })}>
            {CATEGORIES.map((valeur) => (
              <option key={valeur} value={valeur}>
                {t(`inventaire.categorie_${valeur}`)}
              </option>
            ))}
          </Select>
          <Select label={t('inventaire.etat_col')} {...register('etat', { required: true })}>
            {ETATS.map((valeur) => (
              <option key={valeur} value={valeur}>
                {t(`inventaire.etat_${valeur}`)}
              </option>
            ))}
          </Select>
        </div>

        <div className="grid grid-cols-2 gap-3">
          <Input
            label={t('inventaire.quantite_col')}
            type="number"
            min={1}
            error={errors.quantite?.message}
            {...register('quantite', { required: true, min: { value: 1, message: t('inventaire.quantite_min') } })}
          />
          <MontantInput
            label={t('inventaire.valeur_unitaire_label')}
            value={watch('valeur_unitaire')}
            onChange={(v) => setValue('valeur_unitaire', v)}
          />
        </div>

        {/* Renseigner ce prix suffit a faire apparaitre l'article au comptoir :
            c'est ce qui distingue une fourniture vendue du mobilier de l'ecole.
            (Pas d'icône ici : MontantInput ne supporte pas `icon`, contrairement à Input.) */}
        <MontantInput
          label={t('inventaire.prix_vente_label')}
          placeholder={t('inventaire.prix_vente_placeholder')}
          value={watch('prix_vente')}
          onChange={(v) => setValue('prix_vente', v)}
        />

        <Input label={t('inventaire.localisation_col')} placeholder={t('inventaire.localisation_placeholder')} {...register('localisation')} />
        <Input label={t('inventaire.date_acquisition_label')} type="date" {...register('date_acquisition')} />
        <Input label={t('inventaire.notes_label')} placeholder={t('inventaire.notes_placeholder')} {...register('notes')} />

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
 * File d'attente du matériel signalé par le personnel depuis son espace
 * (« Matériel reçu » — cf. MesArticlesInventairePage). Valider crée
 * réellement l'article ; rejeter la clôt avec un motif que l'employé
 * retrouve dans son espace.
 */
function DemandesArticlesSection({ onTraitee }: { onTraitee: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [statut, setStatut] = useState<StatutDemandeArticle | ''>('en_attente')
  const [demandeARejeter, setDemandeARejeter] = useState<DemandeArticleInventaire | null>(null)
  const [traitementId, setTraitementId] = useState<number | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['demandes-articles-inventaire', statut || 'toutes'],
    queryFn: () => fetchDemandesArticles(statut || undefined),
  })

  const invalider = () => {
    queryClient.invalidateQueries({ queryKey: ['demandes-articles-inventaire'] })
    // Une validation crée un article : la liste et les stats de l'inventaire changent aussi.
    onTraitee()
  }

  const valider = async (d: DemandeArticleInventaire) => {
    setTraitementId(d.id)
    try {
      await validerDemandeArticle(d.id)
      succes("Demande validée, article ajouté à l'inventaire.")
      invalider()
    } catch (e) {
      erreur((e as ApiError).message)
    } finally {
      setTraitementId(null)
    }
  }

  if (isLoading) return <Spinner />

  return (
    <div className="flex flex-col gap-3">
      <div className="flex justify-end">
        <Select value={statut} onChange={(e) => setStatut(e.target.value as StatutDemandeArticle | '')} className="w-48">
          <option value="en_attente">En attente</option>
          <option value="validee">Validées</option>
          <option value="rejetee">Rejetées</option>
          <option value="">Toutes</option>
        </Select>
      </div>

      {!data?.length ? (
        <EmptyState label="Aucune demande dans cet état." />
      ) : (
        data.map((d) => (
          <Card key={d.id}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <p className="font-display text-base font-bold text-navy-900">{d.donnees.nom} (x{d.donnees.quantite})</p>
                <p className="mt-0.5 text-xs text-navy-400">
                  {d.personnel?.nom_complet ?? '—'} · {d.personnel?.fonction ?? '—'} · signalé le{' '}
                  {new Date(d.created_at).toLocaleDateString('fr-FR')}
                </p>
              </div>
              <Badge tone={TONE_DEMANDE[d.statut]}>{LIBELLES_DEMANDE[d.statut]}</Badge>
            </div>

            <p className="mt-3 rounded-lg bg-cream-100 px-3 py-2 text-xs text-navy-600">
              {t(`inventaire.categorie_${d.donnees.categorie}`)}
              {d.donnees.etat ? ` · État : ${d.donnees.etat}` : null}
              {d.donnees.localisation ? ` · Localisation : ${d.donnees.localisation}` : null}
            </p>

            {d.donnees.notes && <p className="mt-3 rounded-lg bg-cream-100 px-3 py-2 text-xs text-navy-600">{d.donnees.notes}</p>}

            {d.photo_url && (
              <a href={d.photo_url} target="_blank" rel="noreferrer" className="mt-3 inline-block">
                <img src={d.photo_url} alt="" className="h-20 w-20 rounded-lg border border-navy-100 object-cover" />
              </a>
            )}

            {d.statut === 'rejetee' && d.motif_rejet && (
              <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">
                <b>Motif du rejet :</b> {d.motif_rejet}
              </p>
            )}

            {d.statut === 'en_attente' && (
              <div className="mt-3 flex justify-end gap-2">
                <Button variant="secondary" onClick={() => setDemandeARejeter(d)} disabled={traitementId === d.id}>
                  <X className="h-4 w-4" />
                  Rejeter
                </Button>
                <Button onClick={() => valider(d)} disabled={traitementId === d.id}>
                  <Check className="h-4 w-4" />
                  Valider
                </Button>
              </div>
            )}
          </Card>
        ))
      )}

      {demandeARejeter && (
        <RejeterDemandeArticleModal
          demande={demandeARejeter}
          onClose={() => setDemandeARejeter(null)}
          onRejetee={() => {
            setDemandeARejeter(null)
            invalider()
          }}
        />
      )}
    </div>
  )
}

function RejeterDemandeArticleModal({
  demande,
  onClose,
  onRejetee,
}: {
  demande: DemandeArticleInventaire
  onClose: () => void
  onRejetee: () => void
}) {
  const [motif, setMotif] = useState('')
  const [enCours, setEnCours] = useState(false)

  const rejeter = async () => {
    if (motif.trim().length < 3) return
    setEnCours(true)
    try {
      await rejeterDemandeArticle(demande.id, motif.trim())
      succes('Demande rejetée.')
      onRejetee()
    } catch (e) {
      erreur((e as ApiError).message)
    } finally {
      setEnCours(false)
    }
  }

  return (
    <Modal title={`Rejeter la demande — ${demande.donnees.nom}`} onClose={onClose}>
      <div className="flex flex-col gap-4">
        <p className="rounded-xl bg-cream-100 px-3 py-2 text-xs text-navy-500">
          Le motif sera visible par l'employé dans son espace « Matériel reçu ».
        </p>

        <Textarea label="Motif du rejet" value={motif} onChange={(e) => setMotif(e.target.value)} />

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            Annuler
          </Button>
          <Button variant="danger" onClick={rejeter} disabled={enCours || motif.trim().length < 3}>
            Confirmer le rejet
          </Button>
        </div>
      </div>
    </Modal>
  )
}

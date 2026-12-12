import { useEffect, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Download, Eye, Upload } from 'lucide-react'
import { http } from '@/shared/lib/http'
import { Modal } from '@/shared/ui/Modal'
import { Button } from '@/shared/ui/Button'
import { Select } from '@/shared/ui/Field'
import type { ApiError } from '@/shared/types/api'

/**
 * Ce que l'import doit faire des valeurs déjà saisies que le fichier
 * contredit. Miroir de `App\Support\ModeImportNotes` côté serveur.
 */
type ModeConflit = 'remplacer' | 'completer'

interface ImportResult {
  imported: number
  failed: number
  /** Renseignés uniquement par les imports qui savent réactualiser des lignes existantes. */
  updated?: number
  ignored?: number
  /** Cellules laissées de côté par le mode « garder les notes déjà saisies ». */
  ignorees?: number
  /** Accès de connexion ouverts par l'import (personnel). */
  comptes_ouverts?: number
  /** Affectations classe ↔ matière rattachées au passage (import des matières). */
  affectations?: number
  /** Dettes antérieures reprises depuis le fichier de situation (import des élèves). */
  dettes?: number
  dettes_montant?: number
  dettes_ignorees?: number
  /** Versements supplémentaires d'un élève répété dans le fichier (import des préinscriptions). */
  paiements?: number
  /** Libellés que l'import n'a pas su rattacher, avec le nombre de lignes concernées. */
  classes_introuvables?: Record<string, number>
  enseignants_introuvables?: Record<string, number>
  affectations_non_rattachees?: Record<string, number>
  /** Noms de trajet qu'un import d'arrêts n'a pas su résoudre. */
  trajets_introuvables?: Record<string, number>
  /** Noms de matière hors catalogue (import d'emploi du temps). */
  matieres_introuvables?: Record<string, number>
  /**
   * Détail ligne par ligne des échecs, quand l'import le fournit (ex.
   * préinscriptions). `ligne` est relative au lot (`decoupe`) qui l'a
   * renvoyée — sans `lot`, un même numéro de ligne réapparaîtrait
   * identique à chaque lot puisque chacun est un petit fichier à part.
   */
  erreurs?: ImportFailure[]
  /** Même détail, sous le nom renvoyé par les imports basés sur Laravel Excel. */
  errors?: unknown[]
  /** Erreurs métier parfois ajoutées à côté des erreurs de validation Excel. */
  erreurs_metier?: unknown[]
}

interface ImportProgress {
  processed: number
  total: number
  current_name: string | null
}

/**
 * Conflit détecté par un import « valeur par valeur » (notes, absences…) :
 * le fichier contredit une valeur déjà saisie. Toujours `valeur_actuelle` /
 * `valeur_fichier`, le reste varie selon la ressource (élève, séquence…) —
 * on l'affiche tel quel plutôt que de connaître chaque forme à l'avance.
 */
export interface ConflitImport {
  valeur_actuelle: unknown
  valeur_fichier: unknown
  [cle: string]: unknown
}

function libelleConflit(conflit: ConflitImport): string {
  // `nom_complet` (élève) suffit à identifier la ligne quand il est présent ;
  // sinon on affiche tout ce qui reste hormis les deux valeurs comparées et
  // le simple identifiant numérique, peu lisible seul.
  if (typeof conflit.nom_complet === 'string' && conflit.nom_complet) return conflit.nom_complet

  return Object.entries(conflit)
    .filter(([cle]) => !['valeur_actuelle', 'valeur_fichier', 'eleve_id'].includes(cle))
    .map(([, valeur]) => texteDepuis(valeur))
    .filter(Boolean)
    .join(' · ') || '—'
}

/**
 * Un 409 d'import « avec conflits » renvoie `errors.conflits` plutôt que la
 * forme habituelle `Record<champ, messages[]>` — on le détecte ainsi sans
 * casser les imports qui n'ont jamais ce cas (tout le reste du catalogue).
 */
function extraireConflits(errors: unknown): { conflits: ConflitImport[]; failed: number } | null {
  if (!estObjet(errors) || !Array.isArray(errors.conflits)) return null
  return {
    conflits: errors.conflits as ConflitImport[],
    failed: nombreOuNull(errors.failed) ?? 0,
  }
}

interface ImportFailure {
  ligne: number | null
  lot?: number
  message: string
  nom?: string | null
  donnees?: Record<string, unknown>
}

function estObjet(valeur: unknown): valeur is Record<string, unknown> {
  return typeof valeur === 'object' && valeur !== null && !Array.isArray(valeur)
}

function nombreOuNull(valeur: unknown): number | null {
  if (typeof valeur === 'number' && Number.isFinite(valeur)) return valeur
  if (typeof valeur === 'string' && valeur.trim() !== '' && Number.isFinite(Number(valeur))) return Number(valeur)
  return null
}

function texteDepuis(valeur: unknown): string {
  if (typeof valeur === 'string') return valeur
  if (typeof valeur === 'number' || typeof valeur === 'boolean') return String(valeur)
  if (Array.isArray(valeur)) return valeur.map(texteDepuis).filter(Boolean).join(' ')
  if (estObjet(valeur)) return Object.values(valeur).map(texteDepuis).filter(Boolean).join(' ')
  return ''
}

function erreurDepuisTexte(texte: string): ImportFailure {
  const message = texte.trim()
  const correspondance = message.match(/^(?:Ligne|Row)\s+(\d+)(?:\s+\(([^)]+)\))?\s*:\s*(.+)$/i)

  return {
    ligne: correspondance ? Number(correspondance[1]) : null,
    nom: correspondance?.[2] ?? null,
    message: correspondance?.[3]?.trim() || message || "Erreur d'import.",
  }
}

function normaliserErreurImport(erreur: unknown): ImportFailure | null {
  if (typeof erreur === 'string') return erreurDepuisTexte(erreur)
  if (!estObjet(erreur)) return null

  const donnees = estObjet(erreur.donnees)
    ? erreur.donnees
    : estObjet(erreur.values)
      ? estObjet(erreur.values._donnees) ? erreur.values._donnees : erreur.values
      : undefined
  const ligne = nombreOuNull(erreur.ligne ?? erreur.row ?? erreur.line ?? erreur.numero)
  const nom = texteDepuis(
    erreur.nom
      ?? erreur.name
      ?? erreur.nom_complet
      ?? donnees?.nom
      ?? donnees?.nom_eleve
      ?? donnees?.nom_complet,
  ) || null
  const attribut = texteDepuis(erreur.attribute ?? erreur.champ)
  const messageBrut = texteDepuis(erreur.message ?? erreur.erreur ?? erreur.error ?? erreur.errors ?? erreur.motif)
  const message = [attribut, messageBrut].filter(Boolean).join(' : ') || "Erreur d'import."

  return { ligne, lot: nombreOuNull(erreur.lot) ?? undefined, message, nom, donnees }
}

function normaliserErreursImport(resultat: ImportResult): ImportFailure[] {
  return [
    ...(resultat.erreurs ?? []),
    ...(resultat.errors ?? []),
    ...(resultat.erreurs_metier ?? []),
  ]
    .map(normaliserErreurImport)
    .filter((erreur): erreur is ImportFailure => erreur !== null)
}

/**
 * Choix que l'utilisateur pose avant d'envoyer le fichier, quand celui-ci ne
 * suffit pas à le déduire — le cycle d'un catalogue de matières, par exemple :
 * un fichier de secondaire et un fichier de primaire se ressemblent trop pour
 * qu'on devine lequel on lit. Chaque option annonce les colonnes qu'elle
 * attend, l'aide affichée suivant la sélection.
 */
export interface ChoixImport {
  nom: string
  label: string
  defaut: string
  options: { valeur: string; libelle: string; colonnes?: string[] }[]
}

/**
 * Import en petits lots plutôt qu'en un seul envoi : au-delà de quelques
 * centaines de lignes, une requête unique dépasse facilement le délai
 * d'exécution du serveur — sans qu'on puisse le changer sans accès devops.
 * Le fichier est d'abord déposé (`preparerUrl`), qui répond un jeton et un
 * nombre de lots ; chacun est ensuite traité par sa propre requête vers
 * `${traiterUrl}/{jeton}`, les résultats s'additionnant au fil de l'eau.
 */
export interface ImportDecoupe {
  preparerUrl: string
  traiterUrl: string
}

export interface ImportAnneeScolaire {
  id: number
  libelle: string
  is_active: boolean
}

export interface ImportEcole {
  id: number
  nom: string
}

export function ImportModal({
  title,
  url,
  columns,
  choix,
  anneesScolaires,
  anneeScolaireId,
  ecoles,
  ecoleId,
  extraFields,
  progressUrl,
  decoupe,
  onClose,
  onImported,
  onChoixChange,
  note,
  autoriseCompleter,
}: {
  title: string
  url: string
  columns: string[]
  choix?: ChoixImport
  anneesScolaires?: ImportAnneeScolaire[]
  anneeScolaireId?: number
  /**
   * Écoles parmi lesquelles choisir l'établissement visé par l'import — pour
   * un super admin en mode agrégé (« Toutes les écoles »), sans quoi le
   * serveur en résoudrait une au hasard (`Tenant::schoolId()`) et l'import
   * échouerait pour tout élève qui ne s'y trouve pas. Sans effet sur le
   * contexte global de l'appli : l'en-tête `X-School-Id` n'est posé que sur
   * les requêtes de cet import.
   */
  ecoles?: ImportEcole[]
  ecoleId?: number
  extraFields?: Record<string, string | number>
  progressUrl?: string
  /** Bascule l'envoi en petits lots successifs — voir `ImportDecoupe`. Incompatible avec `progressUrl`, sans objet ici. */
  decoupe?: ImportDecoupe
  onClose: () => void
  onImported: () => void
  /** Prévient l'appelant d'un changement de choix (ex. cycle) — pour en déduire un contexte, comme l'école visée. */
  onChoixChange?: (valeur: string) => void
  /** Précision affichée sous le choix — ex. l'établissement que le fichier va effectivement viser. */
  note?: ReactNode
  /**
   * Ouvre la troisième issue devant un conflit : ne remplir que les cellules
   * encore vides, en laissant intactes celles que le fichier contredit.
   *
   * Posée par les seuls écrans dont le serveur connaît `mode=completer` (les
   * imports de notes). Ailleurs, le bouton resterait sans effet : la requête
   * repartirait sans `confirmer_remplacement` et se ferait refuser une
   * seconde fois, ce qui se lirait comme une panne.
   */
  autoriseCompleter?: boolean
}) {
  const { t } = useTranslation()
  const [file, setFile] = useState<File | null>(null)
  const [choisi, setChoisi] = useState(choix?.defaut ?? '')
  const [anneeChoisie, setAnneeChoisie] = useState(String(anneeScolaireId ?? ''))
  const [ecoleChoisie, setEcoleChoisie] = useState(String(ecoleId ?? ecoles?.[0]?.id ?? ''))
  // `anneesScolaires` (prop) reflète l'école du contexte global de la page
  // appelante, pas forcément celle choisie ci-dessous : chaque école a ses
  // propres lignes `AnneeScolaire` (même « 2026-2027 » n'est pas le même id
  // d'une école à l'autre), donc dès que `ecoles` est fourni on va chercher
  // la vraie liste pour l'école sélectionnée plutôt que de se fier à ce
  // qu'a chargé la page — sans quoi l'import échoue en toute légitimité
  // côté serveur avec un id d'année qui n'appartient pas à cette école.
  const [anneesPourEcole, setAnneesPourEcole] = useState<ImportAnneeScolaire[] | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [result, setResult] = useState<ImportResult | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [detailsErreur, setDetailsErreur] = useState<string[]>([])
  const [progress, setProgress] = useState<ImportProgress | null>(null)
  const [progressToken, setProgressToken] = useState<string | null>(null)
  const [erreurSelectionnee, setErreurSelectionnee] = useState<{
    message: string
    erreurs: ImportFailure[]
  } | null>(null)
  const [conflitInfo, setConflitInfo] = useState<{ conflits: ConflitImport[]; failed: number } | null>(null)

  const exporterErreurs = (erreurs: ImportFailure[], nomFichier: string) => {
    const lignes: Record<string, unknown>[] = erreurs.map((erreur) => ({
      Ligne: erreur.ligne ?? '',
      Nom: erreur.nom ?? '',
      Erreur: erreur.message,
      ...erreur.donnees,
    }))
    const colonnes = [...new Set(lignes.flatMap((ligne) => Object.keys(ligne)))]
    const csv = [
      colonnes.join(';'),
      ...lignes.map((ligne) => colonnes.map((colonne) => {
        const valeur = String(ligne[colonne] ?? '').replace(/"/g, '""')
        return `"${valeur}"`
      }).join(';')),
    ].join('\r\n')
    const lien = document.createElement('a')
    lien.href = URL.createObjectURL(new Blob([`\uFEFF${csv}`], { type: 'text/csv;charset=utf-8' }))
    lien.download = `${nomFichier}.csv`
    lien.click()
    URL.revokeObjectURL(lien.href)
  }

  useEffect(() => {
    if (!submitting || !progressUrl || !progressToken) return
    const timer = window.setInterval(() => {
      void http.get<{ data: ImportProgress }>(`${progressUrl}/${progressToken}`)
        .then(({ data }) => setProgress(data.data))
        .catch(() => undefined)
    }, 700)

    return () => window.clearInterval(timer)
  }, [progressToken, progressUrl, submitting])

  useEffect(() => {
    if (!ecoles || !ecoleChoisie) return
    let annule = false
    void http.get<{ data: ImportAnneeScolaire[] }>('/annees-scolaires', { headers: { 'X-School-Id': ecoleChoisie } })
      .then(({ data }) => {
        if (annule) return
        setAnneesPourEcole(data.data)
        setAnneeChoisie((actuelle) =>
          data.data.some((a) => String(a.id) === actuelle)
            ? actuelle
            : String(data.data.find((a) => a.is_active)?.id ?? ''),
        )
      })
      .catch(() => { if (!annule) setAnneesPourEcole([]) })
    return () => { annule = true }
  }, [ecoles, ecoleChoisie])

  // Sans `ecoles` (la quasi-totalité des imports), rien ne change : la liste
  // fournie par la page reste la source — elle correspond déjà à l'unique
  // école du contexte, jamais choisie dans ce modal.
  const anneesAffichees = ecoles ? anneesPourEcole : anneesScolaires

  // Les colonnes attendues dépendent du choix : afficher celles du primaire à
  // qui importe un fichier de secondaire l'enverrait corriger le mauvais.
  const colonnesAttendues = choix?.options.find((o) => o.valeur === choisi)?.colonnes ?? columns
  /**
   * Le mode n'est posé que sur le renvoi déclenché depuis le panneau de
   * conflits (voir plus bas) : jamais sur le premier essai, pour que le
   * serveur ait toujours l'occasion de signaler un conflit avant qu'on ne
   * l'écrase.
   *
   * `confirmer_remplacement` accompagne encore « remplacer » : les autres
   * imports partageant ce modal (absences, par exemple) ne connaissent que
   * ce drapeau-là, et ignorent `mode` sans broncher.
   */
  const construireChamps = (mode?: ModeConflit): Record<string, string | number> => ({
    ...extraFields,
    ...(anneeChoisie ? { annee_scolaire_id: anneeChoisie } : {}),
    ...(mode ? { mode } : {}),
    ...(mode === 'remplacer' ? { confirmer_remplacement: 1 } : {}),
  })
  // Ne cible qu'une requête à la fois — jamais le contexte global de l'appli
  // (cf. `ImportEcole` ci-dessus) : c'est ce qui permet à un super admin en
  // mode agrégé de choisir l'école visée sans quitter « Toutes les écoles ».
  const enTetesEcole = ecoles && ecoleChoisie ? { 'X-School-Id': ecoleChoisie } : undefined

  const handleSubmitDecoupe = async (
    decoupeConfig: ImportDecoupe,
    fichier: File,
    champsSupplementaires: Record<string, string | number>,
  ) => {
    const formData = new FormData()
    formData.append('file', fichier)
    if (choix) formData.append(choix.nom, choisi)
    Object.entries(champsSupplementaires).forEach(([key, value]) => formData.append(key, String(value)))

    const { data: prepare } = await http.post<{ data: { token: string; lots: number } }>(
      decoupeConfig.preparerUrl,
      formData,
      { headers: { 'Content-Type': 'multipart/form-data', ...enTetesEcole } },
    )
    const { token: lotToken, lots } = prepare.data
    setProgress({ processed: 0, total: lots, current_name: null })

    // Additionnés au fil des lots plutôt que renvoyés en un bloc : chaque
    // requête ne porte que le résultat de son propre lot.
    const agrege: ImportResult = { imported: 0, failed: 0 }
    const cartes: (keyof ImportResult)[] = ['classes_introuvables', 'enseignants_introuvables', 'affectations_non_rattachees', 'trajets_introuvables', 'matieres_introuvables']

    for (let i = 0; i < lots; i++) {
      const { data: lot } = await http.post<{ data: ImportResult }>(
        `${decoupeConfig.traiterUrl}/${lotToken}`,
        { index: i, ...champsSupplementaires },
        { headers: enTetesEcole },
      )
      const r = lot.data

      for (const cle of ['imported', 'failed', 'updated', 'ignored', 'ignorees', 'dettes', 'dettes_montant', 'dettes_ignorees', 'affectations', 'comptes_ouverts', 'paiements'] as const) {
        if (r[cle] !== undefined) agrege[cle] = (agrege[cle] ?? 0) + r[cle]!
      }
      for (const cle of cartes) {
        const libelles = r[cle] as Record<string, number> | undefined
        if (!libelles) continue
        const courant = (agrege[cle] as Record<string, number> | undefined) ?? {}
        for (const [nom, n] of Object.entries(libelles)) courant[nom] = (courant[nom] ?? 0) + n
          ; (agrege[cle] as Record<string, number>) = courant
      }
      const erreursLot = normaliserErreursImport(r)
      if (erreursLot.length > 0) {
        agrege.erreurs = [...(agrege.erreurs ?? []), ...erreursLot.map((e) => ({ ...e, lot: e.lot ?? i + 1 }))]
      }

      setProgress({ processed: i + 1, total: lots, current_name: null })
    }

    setResult(agrege)
  }

  const handleSubmit = async (mode?: ModeConflit) => {
    if (!file) return
    setSubmitting(true)
    setError(null)
    setDetailsErreur([])
    setResult(null)
    setErreurSelectionnee(null)
    setConflitInfo(null)
    const champsSupplementaires = construireChamps(mode)
    const token = progressUrl && !decoupe ? crypto.randomUUID() : null
    setProgressToken(token)
    setProgress(progressUrl || decoupe ? { processed: 0, total: 0, current_name: null } : null)
    try {
      if (decoupe) {
        await handleSubmitDecoupe(decoupe, file, champsSupplementaires)
        onImported()
        return
      }

      const formData = new FormData()
      formData.append('file', file)
      if (choix) formData.append(choix.nom, choisi)
      Object.entries(champsSupplementaires).forEach(([key, value]) => formData.append(key, String(value)))
      if (token) formData.append('progress_token', token)

      const { data } = await http.post<{ data: ImportResult }>(url, formData, {
        headers: { 'Content-Type': 'multipart/form-data', ...enTetesEcole },
      })
      setResult(data.data)
      onImported()
    } catch (err) {
      const apiError = err as ApiError
      // Conflit (409) : valeurs déjà saisies et différentes du fichier — on
      // laisse choisir plutôt que d'écraser ou d'ignorer silencieusement.
      const conflits = apiError.status === 409 ? extraireConflits(apiError.errors) : null
      if (conflits) {
        setConflitInfo(conflits)
      } else {
        setError(apiError.message)
        setDetailsErreur(Object.entries(apiError.errors ?? {}).map(([champ, messages]) => `${champ} : ${texteDepuis(messages)}`))
      }
    } finally {
      setSubmitting(false)
    }
  }

  const erreursImport = result ? normaliserErreursImport(result) : []

  return (
    <Modal title={title} onClose={onClose}>
      <div className="flex flex-col gap-4">
        {choix && (
          <Select
            label={choix.label}
            value={choisi}
            onChange={(e) => {
              setChoisi(e.target.value)
              onChoixChange?.(e.target.value)
            }}
          >
            {choix.options.map((option) => (
              <option key={option.valeur} value={option.valeur}>
                {option.libelle}
              </option>
            ))}
          </Select>
        )}

        {anneesAffichees && anneesAffichees.length > 0 && (
          <Select
            label="Année scolaire de l'import"
            value={anneeChoisie}
            onChange={(e) => setAnneeChoisie(e.target.value)}
          >
            {anneesAffichees.map((annee) => (
              <option key={annee.id} value={annee.id}>
                {annee.libelle}{annee.is_active ? ' (active)' : ''}
              </option>
            ))}
          </Select>
        )}

        {ecoles && ecoles.length > 0 && (
          <Select
            label="École visée par l'import"
            value={ecoleChoisie}
            onChange={(e) => setEcoleChoisie(e.target.value)}
          >
            {ecoles.map((ecole) => (
              <option key={ecole.id} value={ecole.id}>
                {ecole.nom}
              </option>
            ))}
          </Select>
        )}

        {note}

        <div className="rounded-lg bg-cream-100 p-3 text-xs text-navy-500">
          <p className="mb-1 font-semibold">{t('import.template_hint')}</p>
          <code className="text-navy-700">{colonnesAttendues.join(', ')}</code>
        </div>

        <label className="flex flex-col gap-1.5">
          <span className="text-xs font-semibold uppercase tracking-wide text-navy-500">{t('import.file')}</span>
          <input
            type="file"
            accept=".xlsx,.xls,.csv"
            onChange={(e) => {
              setFile(e.target.files?.[0] ?? null)
              setResult(null)
              setError(null)
              setDetailsErreur([])
              setErreurSelectionnee(null)
              setConflitInfo(null)
            }}
            className="w-full rounded-xl border border-navy-200 bg-white px-3.5 py-2.5 text-sm shadow-soft file:mr-3 file:rounded-lg file:border-0 file:bg-navy-700 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-cream-50"
          />
        </label>

        {error && (
          <div role="alert" className="break-words text-sm text-red-500">
            <p>{error}</p>
            {detailsErreur.map((detail, index) => <p key={index}>{detail}</p>)}
          </div>
        )}
        {submitting && progress && (
          <div className="rounded-lg border border-navy-100 bg-cream-50 p-3" aria-live="polite">
            <div className="mb-2 flex items-center justify-between gap-3 text-xs font-semibold text-navy-600">
              <span className="truncate">{progress.current_name ?? t('import.processing')}</span>
              <span className="flex-none">{progress.total > 0 ? `${progress.processed}/${progress.total}` : '…'}</span>
            </div>
            <div className="h-2 overflow-hidden rounded-full bg-navy-100">
              <div
                className="h-full rounded-full bg-gold-500 transition-[width] duration-300"
                style={{ width: `${progress.total > 0 ? Math.min(100, progress.processed * 100 / progress.total) : 8}%` }}
              />
            </div>
          </div>
        )}
        {conflitInfo && (
          <div className="flex flex-col gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3">
            <p className="text-sm font-semibold text-amber-700">
              {t('import.conflits_titre', { count: conflitInfo.conflits.length })}
            </p>
            {!!conflitInfo.failed && (
              <p className="text-xs text-amber-600">{t('import.conflits_failed', { count: conflitInfo.failed })}</p>
            )}
            <div className="max-h-64 overflow-y-auto rounded-lg border border-amber-100 bg-white">
              <table className="w-full text-xs">
                <thead>
                  <tr className="border-b border-amber-100 text-left text-amber-700">
                    <th className="px-2 py-1">{t('import.conflit_ligne')}</th>
                    <th className="px-2 py-1">{t('import.conflit_valeur_actuelle')}</th>
                    <th className="px-2 py-1">{t('import.conflit_valeur_fichier')}</th>
                  </tr>
                </thead>
                <tbody>
                  {conflitInfo.conflits.map((conflit, index) => (
                    <tr key={index} className="border-b border-amber-50 last:border-0">
                      <td className="px-2 py-1 text-navy-600">{libelleConflit(conflit)}</td>
                      <td className="px-2 py-1 font-semibold text-navy-700">{texteDepuis(conflit.valeur_actuelle) || '—'}</td>
                      <td className="px-2 py-1 font-semibold text-gold-600">{texteDepuis(conflit.valeur_fichier) || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="flex flex-wrap justify-end gap-2">
              <Button type="button" variant="secondary" onClick={() => setConflitInfo(null)}>
                {t('common.cancel')}
              </Button>
              {/* La voie du milieu : déposer ce qui manque sans rouvrir ce qui
                  est déjà saisi. Sans elle, un enseignant venu remplir la
                  seconde séquence devait accepter de réécrire la première. */}
              {autoriseCompleter && (
                <Button type="button" variant="secondary" onClick={() => void handleSubmit('completer')}>
                  {t('import.garder_existantes')}
                </Button>
              )}
              <Button type="button" onClick={() => void handleSubmit('remplacer')}>
                {t('import.confirmer_remplacement')}
              </Button>
            </div>
          </div>
        )}
        {result && (
          <div className="flex flex-col gap-1.5 text-sm">
            <p className={result.failed > 0 || erreursImport.length > 0 ? 'text-red-600' : result.imported > 0 || (result.updated ?? 0) > 0 ? 'text-green-600' : 'text-amber-600'}>
              {t('import.result', { imported: result.imported, failed: result.failed })}
              {result.updated ? ` ${t('import.updated', { count: result.updated })}` : ''}
              {result.ignorees ? ` ${t('import.ignorees', { count: result.ignorees })}` : ''}
            </p>
            {result.imported === 0 && !result.updated && !result.ignorees && !result.failed && erreursImport.length === 0 && (
              <p role="alert" className="text-amber-600">
                Aucune ligne n'a été importée. Vérifiez que la première ligne du fichier contient les en-têtes attendus et que les lignes suivantes contiennent les données.
              </p>
            )}
            {result.failed > 0 && erreursImport.length === 0 && (
              <p role="alert" className="text-red-600">Le serveur n'a pas fourni le détail des échecs.</p>
            )}
            {!!result.affectations && (
              <p className="text-navy-500">{t('import.affectations', { count: result.affectations })}</p>
            )}
            {!!result.dettes && (
              <p className="text-navy-500">
                {t('import.dettes', { count: result.dettes, montant: result.dettes_montant?.toLocaleString('fr-FR') })}
              </p>
            )}
            {!!result.dettes_ignorees && (
              <p className="text-navy-400">{t('import.dettes_ignorees', { count: result.dettes_ignorees })}</p>
            )}
            {!!result.paiements && <p className="text-navy-500">{t('import.paiements', { count: result.paiements })}</p>}
            {!!result.ignored && <p className="text-navy-500">{t('import.ignored', { count: result.ignored })}</p>}
            {!!result.comptes_ouverts && (
              <p className="text-navy-500">{t('import.comptes_ouverts', { count: result.comptes_ouverts })}</p>
            )}
            {(
              [
                ['import.classes_introuvables', result.classes_introuvables],
                ['import.enseignants_introuvables', result.enseignants_introuvables],
                ['import.affectations_non_rattachees', result.affectations_non_rattachees],
                ['import.trajets_introuvables', result.trajets_introuvables],
                ['import.matieres_introuvables', result.matieres_introuvables],
              ] as const
            ).map(([cle, libelles]) =>
              libelles && Object.keys(libelles).length > 0 ? (
                <p key={cle} className="text-amber-600">
                  {t(cle)}{' '}
                  <span className="font-semibold">
                    {Object.entries(libelles)
                      .map(([nom, total]) => `${nom} (${total})`)
                      .join(', ')}
                  </span>
                </p>
              ) : null,
            )}
            {erreursImport.length > 0 && (
              <div className="mt-1 flex flex-col gap-1 rounded-lg border border-red-100 bg-red-50 p-2.5">
                <p className="text-xs font-semibold text-red-600">{t('import.erreurs_detail')}</p>
                {Object.entries(
                  erreursImport.reduce<Record<string, ImportFailure[]>>((acc, e) => {
                    acc[e.message] = [...(acc[e.message] ?? []), e]
                    return acc
                  }, {}),
                )
                  .sort(([, a], [, b]) => b.length - a.length)
                  .map(([message, erreurs]) => (
                    <div key={message} className="flex flex-wrap items-center justify-between gap-3 text-xs text-red-500">
                      <span className="min-w-0 flex-1 basis-48 break-words"><span className="font-semibold">{erreurs.length}×</span> {message}</span>
                      <div className="flex flex-none gap-1">
                        <Button type="button" size="sm" variant="secondary" onClick={() => setErreurSelectionnee({ message, erreurs })}>
                          <Eye className="h-3.5 w-3.5" />
                          Lignes
                        </Button>
                        <Button type="button" size="sm" variant="secondary" onClick={() => exporterErreurs(erreurs, 'lignes-en-erreur')}>
                          <Download className="h-3.5 w-3.5" />
                          Exporter
                        </Button>
                      </div>
                    </div>
                  ))}
              </div>
            )}
          </div>
        )}

        <div className="mt-2 flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={onClose}>
            {result ? t('common.close') : t('common.cancel')}
          </Button>
          {!result && !conflitInfo && (
            <Button
              type="button"
              onClick={() => void handleSubmit()}
              disabled={!file || submitting || (!!ecoles?.length && !ecoleChoisie)}
            >
              <Upload className="h-4 w-4" />
              {t('import.submit')}
            </Button>
          )}
        </div>
      </div>
      {erreurSelectionnee && (
        <Modal title="Lignes concernées" onClose={() => setErreurSelectionnee(null)}>
          <div className="flex flex-col gap-3">
            <p className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{erreurSelectionnee.message}</p>
            <div className="max-h-72 overflow-y-auto rounded-lg border border-navy-100">
              {erreurSelectionnee.erreurs.map((erreur, index) => (
                <div key={index} className="flex flex-col gap-1 break-words border-b border-navy-50 px-3 py-2 text-sm last:border-0">
                  <div className="flex justify-between gap-3">
                    <span className="font-semibold text-navy-800">{erreur.ligne ? `Ligne ${erreur.ligne}` : 'Ligne non précisée'}{erreur.nom ? ` · ${erreur.nom}` : ''}</span>
                    {erreur.lot && <span className="text-navy-400">Lot {erreur.lot}</span>}
                  </div>
                  <span className="text-red-600">{erreur.message}</span>
                </div>
              ))}
            </div>
            <div className="flex justify-end gap-2">
              <Button type="button" variant="secondary" onClick={() => exporterErreurs(erreurSelectionnee.erreurs, 'lignes-en-erreur')}>
                <Download className="h-4 w-4" />
                Exporter ces lignes
              </Button>
              <Button type="button" onClick={() => setErreurSelectionnee(null)}>Fermer</Button>
            </div>
          </div>
        </Modal>
      )}
    </Modal>
  )
}

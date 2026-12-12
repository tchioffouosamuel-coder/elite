import { useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Upload } from 'lucide-react'
import { Button } from '@/shared/ui/Button'
import { ImportModal, type ImportAnneeScolaire, type ImportDecoupe, type ImportEcole } from '@/shared/ui/ImportModal'
import { ExportButton } from '@/shared/ui/ExportButton'
import { TemplateDownloadButton } from '@/shared/ui/TemplateDownloadButton'

/**
 * Les trois actions standard d'un modèle « maître » (Importer / Exporter /
 * Télécharger le modèle), à déposer telles quelles dans le `actions` d'un
 * `PageHeader` — un seul endroit à modifier si leur agencement doit changer
 * partout à la fois. `nomFichier` sans extension (ex. `niveaux`), les trois
 * URLs suivent la convention `{model}/import`, `{model}/export`, `{model}/modele`.
 */
export function ImportExportBar({
  titreImport,
  importUrl,
  exportUrl,
  modeleUrl,
  colonnes,
  nomFichier,
  onImported,
  decoupe,
  anneesScolaires,
  ecoles,
  ecoleId,
  peutImporter = true,
  peutExporter = true,
  extraFields,
  exportParams,
  note,
  autoriseCompleter,
}: {
  titreImport: string
  importUrl: string
  exportUrl?: string
  modeleUrl: string
  colonnes: string[]
  nomFichier: string
  onImported: () => void
  /** Bascule l'envoi en petits lots successifs — pour un fichier trop volumineux pour un seul appel (cf. `ImportModal`). */
  decoupe?: ImportDecoupe
  anneesScolaires?: ImportAnneeScolaire[]
  /** École à choisir avant l'import (super admin en mode agrégé) — cf. `ImportModal`. */
  ecoles?: ImportEcole[]
  ecoleId?: number
  /**
   * Importer relève d'un privilège à part (`….import`) : sans lui, le modèle
   * et l'export restent proposés, pas le bouton d'import.
   */
  peutImporter?: boolean
  /** Certaines ressources (ex. absences) n'ont pas d'export, seulement modèle + import. */
  peutExporter?: boolean
  /**
   * Champs fixes ajoutés au corps de l'import (ex. `sequence_id`,
   * `trimestre_id`) — un contexte que le fichier ne porte pas lui-même.
   */
  extraFields?: Record<string, string | number>
  /** Mêmes valeurs que `extraFields`, mais pour les requêtes GET export/modèle. */
  exportParams?: Record<string, string | number | undefined>
  note?: ReactNode
  /** Troisième issue devant un conflit, réservée aux imports de notes — cf. `ImportModal`. */
  autoriseCompleter?: boolean
}) {
  const { t } = useTranslation()
  const [importOuvert, setImportOuvert] = useState(false)

  return (
    <>
      <TemplateDownloadButton url={modeleUrl} params={exportParams} nomFichier={`modele-${nomFichier}.xlsx`} />
      {peutExporter && exportUrl && (
        <ExportButton url={exportUrl} params={exportParams} nomFichier={`${nomFichier}.xlsx`} />
      )}
      {peutImporter && (
        <Button type="button" variant="secondary" onClick={() => setImportOuvert(true)}>
          <Upload className="h-4 w-4" />
          {t('import.submit')}
        </Button>
      )}

      {importOuvert && (
        <ImportModal
          title={titreImport}
          url={importUrl}
          columns={colonnes}
          decoupe={decoupe}
          anneesScolaires={anneesScolaires}
          anneeScolaireId={anneesScolaires?.find((annee) => annee.is_active)?.id}
          ecoles={ecoles}
          ecoleId={ecoleId}
          extraFields={extraFields}
          note={note}
          autoriseCompleter={autoriseCompleter}
          onClose={() => setImportOuvert(false)}
          // Rafraîchit la liste en fond, sans fermer la fenêtre : celle-ci
          // affiche le résultat (« X importées, Y échouées ») juste après —
          // la fermer automatiquement le cachait avant que quiconque ait pu
          // le lire, donnant l'impression que rien ne s'était passé.
          onImported={onImported}
        />
      )}
    </>
  )
}

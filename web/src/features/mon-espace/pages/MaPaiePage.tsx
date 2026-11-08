import { useQuery } from '@tanstack/react-query'
import { Wallet, FileDown } from 'lucide-react'
import { fetchMesBulletinsPaie, type MonBulletinPaie } from '@/features/mon-espace/api'
import { francs } from '@/features/finance/api'
import { ouvrirDocument } from '@/shared/lib/download'
import { PageHeader } from '@/shared/ui/PageHeader'
import { Card } from '@/shared/ui/Card'
import { Button } from '@/shared/ui/Button'
import { Badge } from '@/shared/ui/Badge'
import { Spinner, ErrorState, EmptyState } from '@/shared/ui/Feedback'

const LIBELLE_STATUT: Record<MonBulletinPaie['statut'], string> = {
  valide: 'Validé',
  paye: 'Payé',
}

/** Libre-service : mes bulletins de paie arrêtés, consultables et téléchargeables, un par mois. */
export function MaPaiePage() {
  const { data, isLoading, isError, error } = useQuery({ queryKey: ['mon-espace-paie'], queryFn: fetchMesBulletinsPaie })

  return (
    <div className="flex flex-col gap-5">
      <PageHeader titre="Ma paie" sousTitre="Mes bulletins de salaire, mois par mois." icon={Wallet} />

      {isLoading ? (
        <Spinner />
      ) : isError || !data ? (
        <ErrorState message={error?.message} />
      ) : data.length === 0 ? (
        <Card>
          <EmptyState label="Aucun bulletin de paie disponible pour l'instant." />
        </Card>
      ) : (
        <Card>
          <div className="flex flex-col divide-y divide-navy-50">
            {data.map((b) => (
              <div key={b.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
                <div>
                  <p className="text-sm font-semibold capitalize text-navy-800">{b.periode_libelle}</p>
                  <p className="text-xs text-navy-400">
                    Brut {francs(b.salaire_brut)} · Déductions {francs(b.total_deductions)}
                    {b.date_paiement ? ` · Payé le ${new Date(b.date_paiement).toLocaleDateString('fr-FR')}` : ''}
                  </p>
                </div>
                <div className="flex items-center gap-3">
                  <span className="text-sm font-bold tabular-nums text-navy-900">{francs(b.net_a_payer)}</span>
                  <Badge tone={b.statut === 'paye' ? 'green' : 'gold'}>{LIBELLE_STATUT[b.statut]}</Badge>
                  <Button variant="secondary" onClick={() => ouvrirDocument(`/mon-espace/paie/${b.id}/pdf`)}>
                    <FileDown className="h-4 w-4" />
                  </Button>
                </div>
              </div>
            ))}
          </div>
        </Card>
      )}
    </div>
  )
}

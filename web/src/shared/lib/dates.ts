/**
 * Date ISO (`2026-11-13`) rendue dans la langue de l'interface.
 *
 * `new Date('2026-11-13')` est lu comme minuit UTC : à l'ouest de Greenwich,
 * l'afficher tel quel reculerait d'un jour. Le découpage manuel évite ce
 * décalage — une date de validation affichée la veille ferait douter
 * l'enseignant comme le parent.
 */
export function formatDateCourte(iso: string | null | undefined, locale = 'fr'): string {
  if (!iso) return '—'

  const [annee, mois, jour] = iso.slice(0, 10).split('-').map(Number)

  if (!annee || !mois || !jour) return iso

  return new Date(annee, mois - 1, jour).toLocaleDateString(locale === 'en' ? 'en-GB' : 'fr-FR')
}

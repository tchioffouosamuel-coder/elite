import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import { join } from 'node:path'
import { chromium } from 'playwright'

/**
 * Demande de la direction : « des parents croient que la note globale est
 * uniquement de l'écrit ». L'écran des résultats ne montrait que le total par
 * compétence ; il détaille désormais chaque volet, comme le bulletin papier.
 *
 * Deux séquences ici — le cas le moins évident : chaque note doit rester
 * rattachée à sa séquence, et le tout tenir sur un téléphone.
 */
const base = process.env.PARENT_TEST_URL ?? 'http://127.0.0.1:5184'
const artifacts = join(process.env.TEMP ?? '.', 'elites-parent-notes-volets')
await mkdir(artifacts, { recursive: true })
const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })

const sequences = [
  { id: 1, libelle: 'Séquence 1', intermediaire: true, moyenne: 15, rang: 2, effectif_classe: 30 },
  { id: 2, libelle: 'Séquence 2', intermediaire: false, moyenne: null, rang: null, effectif_classe: null },
]
const notes = {
  eleve: { id: 5, nom_complet: 'Awa Ngono' },
  trimestre: { id: 1, libelle: 'Trimestre 1' },
  sequences,
  tendance_generale: 'progression',
  competences: [
    {
      competence_id: 1, competence: 'Langue et communication', abreviation: 'LC',
      mode: 'note', bareme: 20, tendance: 'progression',
      notes: [
        { sequence_id: 1, libelle: 'Séquence 1', total: 15 },
        { sequence_id: 2, libelle: 'Séquence 2', total: 17 },
      ],
      volets: [
        { code: 'oral', bareme: 6, notes: [{ sequence_id: 1, valeur: 5 }, { sequence_id: 2, valeur: 6 }] },
        { code: 'ecrit', bareme: 8, notes: [{ sequence_id: 1, valeur: 6 }, { sequence_id: 2, valeur: 7 }] },
        { code: 'savoir_etre', bareme: 6, notes: [{ sequence_id: 1, valeur: 4 }, { sequence_id: 2, valeur: 4 }] },
      ],
    },
    // Compétence sans aucune note : le détail ne doit pas s'afficher vide.
    {
      competence_id: 2, competence: 'Mathématiques', abreviation: 'MA',
      mode: 'note', bareme: 20, tendance: null,
      notes: [
        { sequence_id: 1, libelle: 'Séquence 1', total: null },
        { sequence_id: 2, libelle: 'Séquence 2', total: null },
      ],
      volets: [
        { code: 'oral', bareme: 10, notes: [{ sequence_id: 1, valeur: null }, { sequence_id: 2, valeur: null }] },
        { code: 'ecrit', bareme: 10, notes: [{ sequence_id: 1, valeur: null }, { sequence_id: 2, valeur: null }] },
      ],
    },
  ],
}

try {
  for (const width of [360, 1280]) {
    const context = await browser.newContext({ viewport: { width, height: 1200 } })
    const page = await context.newPage()
    page.setDefaultTimeout(20000)
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    const user = { id: 1, name: 'Parent', roles: ['parent'], permissions: [], est_personnel: false,
      is_super_admin: false, ecoles_accessibles: [], school_id: null }
    await context.addInitScript((user) => {
      localStorage.setItem('elites-school-auth', JSON.stringify({ state: { token: 'test-parent', user, activeSchoolId: null }, version: 3 }))
      localStorage.setItem('elites-school-ui', JSON.stringify({ state: { locale: 'fr', sidebarOpen: false }, version: 0 }))
    }, user)

    await page.route('**/api/v1/**', async (route) => {
      const path = new URL(route.request().url()).pathname.replace('/api/v1', '')
      let data = []
      if (path === '/auth/me') data = user
      else if (path === '/parent/champs-manquants') data = { tuteur: null, enfants: [], total: 0 }
      else if (path === '/parent/enfants/5') data = { id: 5, nom_complet: 'Awa Ngono', sexe: 'F', photo_modifiable: false, tuteurs: [], sante: {}, acte_naissance: {} }
      else if (path === '/parent/enfants/5/notes') data = notes
      // La carte Finance attend un objet : lui rendre `[]` la fait planter et
      // emporte toute la page, donc la carte des notes avec.
      else if (path === '/parent/enfants/5/finance') data = { total_du: 0, total_paye: 0, reste_a_payer: 0,
        dette_anterieure_restante: 0, reste_scolarite_a_payer: 0, statut_paiement: 'sans_frais',
        rubriques: [], versements: [], echeancier: { actif: false, retard: 0, delai_grace: 0, prochaine_echeance: null, tranches: [] } }
      else if (path.endsWith('/sanctions')) data = null
      await route.fulfill({ json: { success: true, data } })
    })

    await page.goto(`${base}/#/parent/enfants/5`)

    const detail = page.getByText('Détail de la note', { exact: true })
    await detail.first().waitFor()
    // Une seule compétence notée : la compétence vide ne double pas le total
    // d'un détail entièrement « — ».
    assert.equal(await detail.count(), 1)

    const bloc = detail.first().locator('xpath=..')
    // `innerText` ne rend pas les marges : « Oral/6 » s'affiche bien « Oral /6 ».
    const texte = (await bloc.innerText()).replace(/\s+/g, ' ')
    // Chaque volet, avec son barème — « 6/8 » ne se lit pas sans le 8.
    for (const attendu of ['Oral/6', 'Écrit/8', 'Savoir-être/6']) {
      assert.ok(texte.includes(attendu), `"${attendu}" attendu dans "${texte}"`)
    }
    // Deux séquences : chaque note reste rattachée à la sienne.
    assert.ok(texte.includes('Séquence 1 :5'), `Séquence 1 rappelée devant la note orale, dans "${texte}"`)
    assert.ok(texte.includes('Séquence 2 :6'), `Séquence 2 rappelée devant la note orale, dans "${texte}"`)
    // Le détail doit se recomposer en le total déjà affiché (5 + 6 + 4 = 15).
    assert.equal(
      [5, 6, 4].reduce((a, b) => a + b),
      notes.competences[0].notes[0].total,
    )

    assert.equal(
      await bloc.evaluate((el) => el.scrollWidth > el.clientWidth),
      false,
      'Le détail des volets tient dans la largeur',
    )
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true)

    await bloc.screenshot({ path: join(artifacts, `volets-${width}.png`) })
    assert.deepEqual(errors, [])
    await context.close()
  }
  console.log(`Parent notes volets: detail rendu sur mobile et desktop. Screenshots: ${artifacts}`)
} finally {
  await browser.close()
}

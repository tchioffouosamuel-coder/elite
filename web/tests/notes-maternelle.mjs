import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import { join } from 'node:path'
import { chromium } from 'playwright'

/**
 * Grille de saisie de la maternelle vue du navigateur : on n'y saisit pas de
 * chiffre, on coche un visage. Pendant front de AppreciationMaternelleTest et
 * de RemplissageMaternelleTitulaireTest côté API — ici l'API est simulée, ce
 * qui est testé est l'écran : visages cochables, recliquer efface, séquence
 * fermée en lecture seule, et surtout un POST qui porte `appreciation_id` et
 * jamais `valeur`.
 */

const base = process.env.NOTES_TEST_URL ?? 'http://127.0.0.1:5174'
const artifacts = join(process.env.TEMP ?? '.', 'elites-notes-maternelle')
await mkdir(artifacts, { recursive: true })
const browser = await chromium.launch()
const school = { id: 1, name: 'Elites Nursery', code: 'EN', type: 'maternelle' }

const NIVEAUX = [
  { id: 11, label_fr: 'Acquis', label_en: 'Achieved', emoji: '😀', couleur: '#16a34a', ordre: 1 },
  { id: 12, label_fr: 'En cours', label_en: 'In progress', emoji: '😐', couleur: '#f59e0b', ordre: 2 },
  { id: 13, label_fr: 'Non acquis', label_en: 'Not achieved', emoji: '🙁', couleur: '#dc2626', ordre: 3 },
]
const COMPOSANTES = ['oral', 'ecrit', 'savoir_etre']
const ELEVES = [
  { eleve_id: 5, nom_complet: 'ENFANT UN' },
  { eleve_id: 6, nom_complet: 'ENFANT DEUX' },
]

/**
 * Deux séquences, la seconde fermée à la saisie : la grille doit rendre ses
 * visages en lecture seule sans empêcher la saisie de la première.
 */
function sequencesInitiales() {
  return [
    { id: 1, trimestre_id: 1, ordre: 1, libelle: 'Sequence 1', saisie_ouverte: true },
    { id: 2, trimestre_id: 1, ordre: 2, libelle: 'Sequence 2', saisie_ouverte: false },
  ]
}

/** « ENFANT UN / oral / S1 » part déjà coché « Acquis » : l'écran doit le rendre. */
function lignes(sequences) {
  return ELEVES.map((eleve) => {
    const notes = {}
    const appreciations = {}
    for (const composante of COMPOSANTES) {
      notes[composante] = {}
      appreciations[composante] = {}
      for (const sequence of sequences) {
        notes[composante][sequence.id] = null
        appreciations[composante][sequence.id] =
          eleve.eleve_id === 5 && composante === 'oral' && sequence.id === 1 ? 11 : null
      }
    }
    return { ...eleve, observation: null, notes, appreciations }
  })
}

async function session(viewport = { width: 1280, height: 900 }) {
  const user = {
    id: 1, name: 'Maitresse', email: 'maitresse@example.test', school_id: 1, niveau_id: null,
    roles: [], is_super_admin: false, est_enseignant: true, est_personnel: true,
    ecoles_accessibles: [school], attributions: [],
    permissions: ['notes.view', 'notes.create', 'classes.view', 'trimestres.view'],
  }
  const context = await browser.newContext({ viewport })
  await context.addInitScript((user) => {
    localStorage.setItem('elites-school-auth', JSON.stringify({ state: { token: 'maternelle-test', user, activeSchoolId: 1 }, version: 3 }))
    localStorage.setItem('elites-school-ui', JSON.stringify({ state: { locale: 'fr', sidebarOpen: false }, version: 0 }))
  }, user)
  const page = await context.newPage()
  page.setDefaultTimeout(15000)
  const errors = []
  page.on('pageerror', (e) => errors.push(e.message))

  const sequences = sequencesInitiales()
  const trimestres = [{
    id: 1, annee_scolaire_id: 1, annee_active: true, ordre: 1, libelle: 'Trimestre 1',
    is_active: true, sequences,
  }]
  const writes = []

  await page.route('**/api/v1/**', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    const path = url.pathname.replace('/api/v1', '')
    let data = []

    if (path === '/auth/me') data = user
    else if (path === '/schools') data = [school]
    else if (path === '/trimestres') data = trimestres
    else if (path === '/competences/mes-affectations') {
      data = [{ classe_competence_id: 7, classe_id: 2, classe: 'Petite section A',
        competence: 'Communiquer en anglais', taux_remplissage: 8 }]
    } else if (path === '/classe-competences/7/notes-primaire') {
      if (req.method() === 'POST') {
        writes.push({ path, body: req.postDataJSON() })
        data = { saved: req.postDataJSON().notes.length }
      } else {
        data = {
          mode: 'appreciation',
          composantes: COMPOSANTES,
          sequences: sequences.map((s) => ({ id: s.id, libelle: s.libelle, saisie_ouverte: s.saisie_ouverte })),
          bareme: 0,
          repartition: { oral: 0, ecrit: 0, savoir_etre: 0 },
          appreciations: NIVEAUX,
          lignes: lignes(sequences),
        }
      }
    } else if (path === '/classe-competences/7/appreciations-sequence-primaire') {
      if (req.method() === 'POST') {
        writes.push({ path, body: req.postDataJSON() })
        data = { saved: ELEVES.length }
      } else {
        data = ELEVES.map((e) => ({ ...e, id: null, texte: null }))
      }
    }

    await route.fulfill({ json: { success: true, data, meta: { pagination: { total: 1, current_page: 1, per_page: 1000, last_page: 1 } } } })
  })

  return { context, page, errors, writes, sequences }
}

/** Le visage `niveau` de la cellule élève × volet × séquence. */
function visage(page, eleveId, composante, sequenceId, niveau) {
  return page.locator(`[data-cellule="${eleveId}|${composante}|${sequenceId}"] button[title="${niveau}"]`)
}

async function noOverflow(page) {
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true)
}

try {
  const { context, page, errors, writes } = await session()
  await page.goto(`${base}/#/enseignant/mes-competences/7/notes`)

  // La légende du référentiel annonce les trois niveaux de l'école.
  for (const niveau of NIVEAUX) {
    await page.getByText(niveau.label_fr, { exact: false }).first().waitFor()
  }

  // Aucune saisie chiffrée en maternelle.
  assert.equal(await page.locator('input[type="number"]').count(), 0)

  // 2 élèves × 3 volets × 2 séquences × 3 niveaux de visages.
  const visages = page.locator('button[title="Acquis"], button[title="En cours"], button[title="Non acquis"]')
  assert.equal(await visages.count(), ELEVES.length * COMPOSANTES.length * 2 * NIVEAUX.length)

  // La séquence 2 est fermée : ses visages sont désactivés, ceux de la 1re non.
  assert.equal(await visage(page, 5, 'oral', 2, 'Acquis').isDisabled(), true)
  assert.equal(await visage(page, 5, 'oral', 1, 'Acquis').isDisabled(), false)

  // La cellule déjà renseignée par l'API arrive cochée.
  assert.equal(await visage(page, 5, 'oral', 1, 'Acquis').getAttribute('aria-pressed'), 'true')
  assert.equal(await visage(page, 5, 'oral', 1, 'En cours').getAttribute('aria-pressed'), 'false')

  // Cocher un visage, puis le recliquer pour l'effacer.
  await visage(page, 6, 'ecrit', 1, 'En cours').click()
  assert.equal(await visage(page, 6, 'ecrit', 1, 'En cours').getAttribute('aria-pressed'), 'true')
  await visage(page, 6, 'ecrit', 1, 'En cours').click()
  assert.equal(await visage(page, 6, 'ecrit', 1, 'En cours').getAttribute('aria-pressed'), 'false')

  // Remplissage complet de la séquence ouverte : un visage par élève × volet.
  for (const eleve of ELEVES) {
    for (const composante of COMPOSANTES) {
      await visage(page, eleve.eleve_id, composante, 1, 'Acquis').click()
    }
  }

  await noOverflow(page)
  await page.screenshot({ path: join(artifacts, 'grille-1280.png'), fullPage: true })

  await page.getByRole('button', { name: /Enregistrer/ }).click()
  await page.locator('.swal2-popup').waitFor()

  const notesEnvoyees = writes.find((w) => w.path === '/classe-competences/7/notes-primaire')
  assert.ok(notesEnvoyees, 'La grille doit poster ses notes.')
  const notes = notesEnvoyees.body.notes
  // Seule la séquence ouverte est envoyée : 2 élèves × 3 volets.
  assert.equal(notes.length, ELEVES.length * COMPOSANTES.length)
  assert.equal(notes.every((n) => n.sequence_id === 1), true)
  assert.equal(notes.every((n) => n.appreciation_id === 11), true)
  assert.equal(notes.every((n) => !('valeur' in n)), true, 'La maternelle ne doit jamais poster de valeur chiffree.')
  assert.deepEqual([...new Set(notes.map((n) => n.composante))].sort(), [...COMPOSANTES].sort())

  await page.locator('.swal2-popup').waitFor({ state: 'hidden' })
  assert.deepEqual(errors, [])
  await context.close()

  // Même écran en mobile : la grille scrolle dans son cadre, pas la page.
  const mobile = await session({ width: 390, height: 844 })
  await mobile.page.goto(`${base}/#/enseignant/mes-competences/7/notes`)
  await mobile.page.locator('button[title="Acquis"]').first().waitFor()
  await noOverflow(mobile.page)
  await mobile.page.screenshot({ path: join(artifacts, 'grille-390.png'), fullPage: true })
  assert.deepEqual(mobile.errors, [])
  await mobile.context.close()

  console.log(`Notes maternelle: visages cochables, sequence fermee en lecture seule, POST en appreciation_id. Captures: ${artifacts}`)
} finally {
  await browser.close()
}

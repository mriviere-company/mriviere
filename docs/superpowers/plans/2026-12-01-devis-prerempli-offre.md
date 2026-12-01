# Devis par téléphone prérempli avec l'offre — plan de réalisation (site)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** La page admin « Nouveau devis » reprend le forfait, les montants et la description envoyés par l'outil local, et les forfaits n'affichent plus « .fr ».

**Architecture:** Le fragment `#prefill=` (JSON v1) gagne quatre clés facultatives, lues par `assets/utils/quotePrefill.ts` et appliquées par `QuoteCreateView.vue` ; une migration Doctrine corrige le libellé des forfaits en production.

**Tech Stack:** Vue 3.5 + TypeScript strict, Vitest 2, Symfony 8.2, Doctrine Migrations, PHPUnit 11.

**Spec:** `~/prospection/docs/superpowers/specs/2026-12-01-offres-et-courriels-design.md` §8 et §9 (sur la branche `feat/offres-courriels` du dépôt prospection, puis `main` après fusion).

## Global Constraints

- Règles du `CLAUDE.md` du site : TypeScript strict sans `any`, jamais de SQL hors migration Doctrine, admin en français, un fichier de test par fichier source.
- Travailler sur la branche `feat/devis-prerempli-offre` créée depuis `master` (ce plan y est commité en premier) ; ne jamais pousser ni déployer sans l'accord de Matthieu.
- Contrat (spec §9), version 1 inchangée, clés facultatives : `package` ∈ `starter`, `standard`, `premium` ; `one_shot` et `monthly` : chaînes de dollars `^\d{1,6}(\.\d{2})?$`, strictement positives, au plus 999 999,99 ; `description` : 10 à 5 000 caractères après `trim()`. Une valeur invalide est ignorée seule ; les clés inconnues restent ignorées.
- Ordre d'application : forfait, puis montants (ils l'emportent sur les prix du forfait), puis description.
- Libellé : « Nom de domaine (.fr ou .com) » devient « Nom de domaine (.com ou .ca) ».
- Commits en anglais terminés par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Forfait valide mais montants invalides ou absents : les montants prennent les prix de ce forfait, pas ceux de « standard » chargés par défaut (test tâche 2).
2. Montants préremplis puis chargement des forfaits : le `watch` de `QuotePricingFields` ne les écrase pas (test tâche 2).
3. Fragment de l'ancien outil (sans les nouvelles clés) : comportement identique à aujourd'hui (test tâche 1).
4. Montant `"0"`, `"1000000"`, `"2449,00"` ou nombre JSON : ignoré (test tâche 1).
5. Base de production où le libellé a déjà été modifié à la main : la migration ne casse rien (REPLACE sans effet) (test tâche 3).

---

### Task 1: Lecture des nouvelles clés du préremplissage

**Files:**
- Modify: `assets/utils/quotePrefill.ts`
- Test: `assets/utils/__tests__/quotePrefill.test.ts`

**Interfaces:**
- Produces: `export type QuotePrefill = { company?; name?; email?; phone?; locale?; package?: PackageSlug; oneShot?: string; monthly?: string; description?: string }` (`PackageSlug` importé de `@/types`).

- [ ] **Step 1: Write the failing tests**

```ts
it('reads the offer keys', () => {
  expect(parsePrefill(fragment({ v: 1, company: 'A', package: 'premium', one_shot: '4099', monthly: '99.00',
    description: '  Site PREMIUM de 5 pages : accueil, menu, galerie, actualités, contact.  ' })))
    .toEqual({ company: 'A', package: 'premium', oneShot: '4099', monthly: '99.00',
      description: 'Site PREMIUM de 5 pages : accueil, menu, galerie, actualités, contact.' });
});

it.each([
  [{ package: 'gold' }], [{ one_shot: '0' }], [{ one_shot: '1000000' }], [{ one_shot: '2449,00' }],
  [{ one_shot: 2449 }], [{ monthly: '-5' }], [{ description: 'court' }], [{ description: 'x'.repeat(5001) }],
])('ignores an invalid offer value alone: %o', (extra) => {
  expect(parsePrefill(fragment({ v: 1, company: 'A', ...extra }))).toEqual({ company: 'A' });
});

it('keeps reading the old payload unchanged', () => {
  expect(parsePrefill(fragment({ v: 1, company: 'A', name: 'Marie', locale: 'fr' }))).toEqual({ company: 'A', name: 'Marie', locale: 'fr' });
});
```

- [ ] **Step 2: Run** `npx vitest run assets/utils/__tests__/quotePrefill.test.ts` — Expected: FAIL.
- [ ] **Step 3: Implement** dans `parsePrefill` : `package` via liste blanche ; montants via la regex du contrat puis `dollarsToCents` (`@/utils/money`) > 0 et ≤ 99 999 999 cents, la chaîne d'origine est gardée ; `description` via `text(data.description, 10, 5000)`.
- [ ] **Step 4: Run** `npx vitest run assets/utils/__tests__/quotePrefill.test.ts && npm run type-check` — Expected: PASS.
- [ ] **Step 5: Commit** — `git commit -am "feat(admin): prefill reads package, amounts and description"`

---

### Task 2: Application dans « Nouveau devis »

**Files:**
- Modify: `assets/views/admin/QuoteCreateView.vue`
- Test: `assets/views/admin/__tests__/QuoteCreateView.test.ts`

**Interfaces:**
- Consumes: `QuotePrefill` (tâche 1), `usePackagesStore().bySlug(slug)`, `centsToDollarsInput`.

- [ ] **Step 1: Write the failing tests** (mêmes aides `fragment()`/montage que les tests existants)

```ts
it('applies the package, the amounts and the description', async () => { ... });
  // prefill {package: 'premium', one_shot: '4099', monthly: '99', description: 'Site PREMIUM …'} :
  // select forfait = premium, champs one-shot = '4099', monthly = '99' même après le chargement des forfaits,
  // description remplie ; l'envoi poste package 'premium', 409900 et 9900 cents
it('uses the prefilled package prices when the amounts are missing', async () => { ... });
  // prefill {package: 'starter'} → montants = prix starter du store (1199.00 / 29.00), pas ceux de standard
```

- [ ] **Step 2: Run** `npx vitest run assets/views/admin/__tests__/QuoteCreateView.test.ts` — Expected: FAIL.
- [ ] **Step 3: Implement** dans `onMounted` : avant `ensureLoaded`, `pkg = prefill.package ?? 'standard'`, `oneShot`/`monthly` = valeurs préremplies seulement si **les deux** sont présentes, `description = prefill.description ?? ''` ; après `ensureLoaded`, si `prefill.package` est donné sans montants, appliquer les prix de ce forfait (`centsToDollarsInput` de `bySlug(pkg).oneShotPrice` / `monthlyPrice`).
- [ ] **Step 4: Run** `npm test && npm run type-check` — Expected: PASS (suite Vitest complète).
- [ ] **Step 5: Commit** — `git commit -am "feat(admin): new quote form applies the prefilled offer"`

---

### Task 3: « .fr » retiré des forfaits

**Files:**
- Modify: `src/DataFixtures/AppFixtures.php:77,95,113`
- Create: `migrations/Version20261201000000.php`
- Test: `tests/Integration/Repository/PackageFeaturesTest.php`

- [ ] **Step 1: Write the failing test** — test d'intégration (base de test chargée par les fixtures, comme les autres tests `Integration/Repository`) :

```php
public function testNoPackageFeatureMentionsDotFr(): void
{
    foreach ($this->packages()->findAll() as $package) {
        foreach ($package->getFeatures() as $feature) {
            self::assertStringNotContainsString('.fr', $feature['label']);
        }
    }
}

public function testDomainFeatureNamesComAndCa(): void
{
    // chaque forfait a la caractéristique « Nom de domaine (.com ou .ca) »
}
```

- [ ] **Step 2: Run** `php bin/phpunit --filter PackageFeaturesTest` — Expected: FAIL (« .fr » trouvé).
- [ ] **Step 3: Implement** — fixtures : nouveau libellé ; migration `up` : `UPDATE packages SET features = REPLACE(features, '(.fr ou .com)', '(.com ou .ca)')` ; `down` : l'inverse ; `getDescription()` : « Libellé du nom de domaine des forfaits : .com ou .ca ». Vérifier `grep -rn "\.fr ou" src assets templates tests` vide.
- [ ] **Step 4: Run** `php bin/console doctrine:migrations:migrate --no-interaction --env=test && php bin/phpunit` — Expected: PASS (suite complète).
- [ ] **Step 5: Commit** — `git add migrations/Version20261201000000.php tests/Integration/Repository/PackageFeaturesTest.php && git commit -am "fix(packages): domain feature says .com or .ca, never .fr"`

---

**Après la fusion** (décision de Matthieu, pas dans ce plan) : pousser `master`, attendre la CI, puis `./deploy.sh` (la migration s'exécute au déploiement).

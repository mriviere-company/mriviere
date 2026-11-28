# Devis validé, signé, puis payé — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** remplacer le paiement immédiat du formulaire `/devis` par un parcours demande → validation admin (accepter / modifier / refuser) → signature électronique avec PDF archivé → paiement Stripe.

**Architecture :** le `Quote` porte un cycle de vie explicite (`pending → accepted → signed → deposit_paid → active`, `declined`) dont les transitions vivent dans l'entité. Des services à responsabilité unique orchestrent : jetons de lien (`PaymentLinkTokens`), revue admin (`QuoteReviewService`), signature + PDF (`QuoteSignatureService`, `SignedQuotePdfRenderer`, `SignedQuoteArchive`), paiement (`QuoteCheckoutService` au-dessus d'une interface `CheckoutGateway` implémentée par `StripeService`). Le front ajoute une page publique `/devis/paiement/:id` et des actions dans la fiche admin.

**Tech Stack :** PHP 8.4, Symfony 8, Doctrine ORM 3, MariaDB, stripe-php 15.10, dompdf 3 (nouveau), symfony/clock (déjà installé), Twig (emails + PDF), Vue 3.5 + TS strict, Pinia, vue-i18n 10, Vitest 2, Playwright.

**Spec :** `docs/superpowers/specs/2026-11-28-devis-validation-avant-paiement-design.md` — à lire en entier avant toute tâche ; ce plan renvoie à ses sections (§).

## Global Constraints

- Règles absolues de `CLAUDE.md` : migrations Doctrine uniquement ; `declare(strict_types=1)` ; pas de `mixed` ; controllers fins, logique dans les services ; signature webhook via `Webhook::constructEvent` ; Symfony Mailer ; devise `cad` partout ; aucune chaîne FR/EN en dur dans un `.vue` public (`t()` + `fr.json` **et** `en.json`) ; `var(--…)` uniquement dans les `.vue` ; pas de préfixe `/fr` `/en` sur les pages internes.
- Vues admin : libellés FR en dur, comme les vues admin existantes.
- Twig autorisé uniquement dans `templates/emails/` et `templates/pdf/` (§5.10).
- Validité du lien de paiement : **30 jours** (`P30D`) après chaque acceptation.
- Acompte = `(int) round(totalOneShotCents / 2)` — **une seule** implémentation : `Quote::getDepositCents()`, utilisée partout (API, PDF, Stripe, courriels).
- Fuseau d'affichage des dates de signature : `America/Toronto`.
- Jamais de remboursement ni d'annulation d'abonnement automatique (§5.4).
- Branche de travail : `feature/devis-validation` (créée avant la tâche 1 ; ne jamais commiter sur `master`).
- Chaque commit se termine par la ligne `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Commandes de vérification : `php bin/phpunit`, `npm test`, `npm run type-check`, `npx playwright test` (serveur prod démarré, voir `CLAUDE.md`).

## Review Focus

1. **Double signature** (double-clic, deux onglets) : la seconde requête `POST /api/quotes/{id}/sign` doit répondre 409 sans créer de seconde `QuoteSignature` — test dans la tâche 9.
2. **Ancien lien après re-validation** : le jeton précédent doit donner 404 `link_invalid`, jamais les anciennes données — test dans la tâche 9.
3. **Arrondi de l'acompte sur un montant impair** (ex. création 59 999 ¢) : la page, le PDF et la session Stripe affichent/prélèvent le même acompte (30 000 ¢) — tests dans les tâches 3 et 9.
4. **Signature vide ou invalide** (« Effacer » puis « Signer », data URL non PNG, image trop lourde) : refus côté front et 400 côté serveur — tests dans les tâches 8, 9 et 11.
5. **Caractères accentués et user-agent très long** (« Élodie Bérubé-Gagnon », UA de 600 caractères) : le PDF se génère sans erreur, l'UA est tronqué à 255 — tests dans les tâches 1 et 8.

---

### Task 1 : Cycle de vie du devis et entité de signature

**Files :**
- Modify : `src/Config/QuoteStatus.php`, `src/Entity/Quote.php`, `src/Repository/QuoteRepository.php`
- Create : `src/Exception/InvalidQuoteTransition.php`, `src/Entity/QuoteSignature.php`, `src/Repository/QuoteSignatureRepository.php`, `migrations/Version20261128000000.php`
- Test : `tests/Unit/Entity/QuoteTest.php`, `tests/Unit/Entity/QuoteSignatureTest.php`

**Interfaces :**
- Produces :
  - `QuoteStatus::Accepted = 'accepted'`, `QuoteStatus::Signed = 'signed'` (ajoutés entre `Pending` et `DepositPaid`).
  - `final class InvalidQuoteTransition extends \DomainException` avec `static from(QuoteStatus $current, string $action): self`.
  - `Quote::accept(Package $package, int $oneShotCents, int $monthlyCents, ?string $adminMessage, string $tokenHash, \DateTimeImmutable $expiresAt, \DateTimeImmutable $now): void` — autorisé depuis `pending|accepted|signed`, sinon `InvalidQuoteTransition` ; remplace package, montants, message, hash, expiration, `acceptedAt = $now`, statut `accepted`.
  - `Quote::decline(?string $adminMessage, \DateTimeImmutable $now): void` — depuis `pending|accepted|signed` ; efface hash + expiration du jeton.
  - `Quote::markSigned(): void` — depuis `accepted` uniquement.
  - `Quote::isPaymentLinkExpired(\DateTimeImmutable $now): bool` — vrai si pas d'expiration ou `expiresAt <= now`.
  - `Quote::getDepositCents(): int`, `getAcceptedAt(): ?\DateTimeImmutable`, `getAdminMessage(): ?string`, `getPaymentTokenHash(): ?string`, `getPaymentTokenExpiresAt(): ?\DateTimeImmutable`, `clearCheckoutSession(): void`.
  - `QuoteSignature::__construct(Quote $quote, string $signerName, string $signatureBase64, string $signerEmail, string $ip, string $userAgent, string $cgvVersion, string $locale, string $contentHash, \DateTimeImmutable $signedAt)` — `$userAgent` tronqué à 255 caractères dans le constructeur ; `attachPdf(string $relativePath, string $sha256): void` ; `invalidate(\DateTimeImmutable $at): void` ; `isCurrent(): bool` ; getters pour chaque champ (`getId(): ?int`, `getPdfPath(): ?string`, `getPdfSha256(): ?string`, `getInvalidatedAt(): ?\DateTimeImmutable`, …).
  - `QuoteSignatureRepository::findCurrentFor(Quote $quote): ?QuoteSignature` (dernière non invalidée), `findAllFor(Quote $quote): list<QuoteSignature>` (plus récente d'abord), `findOneForQuote(Quote $quote, int $id): ?QuoteSignature`.
  - `QuoteRepository::findByClientReference(string $quoteId): ?Quote` (parse UUID, `null` si invalide), `countAwaitingPayment(): int` (`accepted` + `signed`).
- Table `quote_signatures` : `id INT AI`, `quote_id CHAR(36)` FK → `quotes(id)` ON DELETE CASCADE, `signer_name VARCHAR(128)`, `signature_png_base64 LONGTEXT`, `signer_email VARCHAR(180)`, `ip VARCHAR(45)`, `user_agent VARCHAR(255)`, `cgv_version VARCHAR(32)`, `locale VARCHAR(5)`, `content_hash CHAR(64)`, `pdf_path VARCHAR(255) NULL`, `pdf_sha256 CHAR(64) NULL`, `signed_at DATETIME`, `invalidated_at DATETIME NULL`, index sur `quote_id`.
- Colonnes ajoutées à `quotes` : `payment_token_hash CHAR(64) NULL`, `payment_token_expires_at DATETIME NULL`, `accepted_at DATETIME NULL`, `admin_message LONGTEXT NULL`.

- [ ] **Step 1 : Écrire les tests qui échouent** (`QuoteTest`, `QuoteSignatureTest`)

```php
public function testAcceptFromPendingStoresEverything(): void
// accept(standardPackage, 69900, 5900, 'Plus de pages', str_repeat('a', 64), $now->modify('+30 days'), $now)
// → status Accepted, package STANDARD, totals 69900/5900, message, hash, acceptedAt == $now
public function testAcceptIsAllowedAgainFromAcceptedAndSigned(): void
public function testAcceptFromDepositPaidThrows(): void           // expectException(InvalidQuoteTransition::class)
public function testDeclineClearsToken(): void                    // hash et expiration null, status Declined
public function testDeclineFromActiveThrows(): void
public function testMarkSignedOnlyFromAccepted(): void            // depuis Pending → InvalidQuoteTransition
public function testPaymentLinkExpiry(): void                     // expiresAt = now → expiré ; now+1s → non expiré ; null → expiré
public function testDepositRoundsHalfCents(): void                // totalOneShot 59999 → getDepositCents() === 30000
// QuoteSignatureTest
public function testUserAgentIsTruncatedTo255(): void             // UA de 600 caractères → strlen === 255
public function testInvalidateMakesItNotCurrent(): void
```

- [ ] **Step 2 : Lancer, vérifier l'échec** — `php bin/phpunit tests/Unit/Entity` → FAIL (méthodes inexistantes).
- [ ] **Step 3 : Implémenter** enum, exception, champs et méthodes de `Quote`, entité + repository `QuoteSignature`, méthodes de `QuoteRepository`, migration (SQL à la main dans le style de `Version20260510200000`, `down()` symétrique).
- [ ] **Step 4 : Vérifier** — `php bin/phpunit tests/Unit/Entity` → PASS ; `php bin/console doctrine:migrations:migrate --no-interaction` puis `php bin/console doctrine:schema:validate` → « The database schema is in sync ».
- [ ] **Step 5 : Commit** — `feat(quote): lifecycle accept/decline/sign and QuoteSignature entity`

---

### Task 2 : Jetons du lien de paiement

**Files :**
- Create : `src/Service/Quote/PaymentLinkTokens.php`, `src/Service/Quote/IssuedToken.php`
- Test : `tests/Unit/Service/Quote/PaymentLinkTokensTest.php`

**Interfaces :**
- Consumes : `Quote::getPaymentTokenHash()`, `getPaymentTokenExpiresAt()`, `getLocale()`, `getId()` (tâche 1).
- Produces :
  - `final readonly class IssuedToken { public function __construct(public string $raw, public string $hash, public \DateTimeImmutable $expiresAt) }`
  - `final readonly class PaymentLinkTokens(ClockInterface $clock, string $publicBaseUrl)` :
    - `issue(): IssuedToken` — `raw` = base64url sans padding de `random_bytes(32)`, `hash` = `hash('sha256', $raw)`, `expiresAt` = maintenant + `P30D`.
    - `matches(Quote $quote, string $raw): bool` — `hash_equals`, faux si hash stocké nul ou `$raw === ''`.
    - `url(Quote $quote, string $raw): string` — `{publicBaseUrl}/devis/paiement/{id}?t={raw}&locale={locale}`.
    - `now(): \DateTimeImmutable` (horloge partagée par les autres services).

- [ ] **Step 1 : Tests qui échouent** (avec `Symfony\Component\Clock\MockClock('2026-11-28 10:00:00')`)

```php
public function testIssueProducesUrlSafeTokenAndHash(): void   // preg_match('/^[A-Za-z0-9_-]{43}$/', raw) ; hash === hash('sha256', raw)
public function testIssueExpiresInThirtyDays(): void           // expiresAt == 2026-12-28 10:00:00
public function testMatches(): void                            // vrai avec le bon raw, faux avec un autre, faux si hash null, faux pour ''
public function testUrl(): void                                // 'https://ex.test/devis/paiement/{id}?t=abc&locale=en'
```

- [ ] **Step 2 : Vérifier l'échec** — `php bin/phpunit tests/Unit/Service/Quote/PaymentLinkTokensTest.php` → FAIL.
- [ ] **Step 3 : Implémenter** les deux classes (autowiring : `ClockInterface` = `Psr\Clock\ClockInterface`, `$publicBaseUrl` déjà lié dans `services.yaml`).
- [ ] **Step 4 : Vérifier** → PASS.
- [ ] **Step 5 : Commit** — `feat(quote): payment link tokens`

---

### Task 3 : Paramètres Checkout et passerelle Stripe

Corrige le bogue d'acompte (§5.4) : l'acompte devient une ligne ponctuelle de la session ; plus d'`InvoiceItem`.

**Files :**
- Create : `src/Service/Payment/CheckoutGateway.php`, `src/Service/Payment/CheckoutSessionRef.php`, `src/Service/Payment/CheckoutSessionParams.php`, `tests/Double/FakeCheckoutGateway.php`, `config/services_test.yaml`
- Modify : `src/Service/StripeService.php` (le mapping `App\Tests\` → `tests/` existe déjà dans `composer.json`)
- Test : `tests/Unit/Service/Payment/CheckoutSessionParamsTest.php`

**Interfaces :**
- Consumes : `Quote::getDepositCents()` (tâche 1).
- Produces :
  - `interface CheckoutGateway { createSession(array $params): CheckoutSessionRef; openUrl(string $sessionId): ?string; expire(string $sessionId): void; }` (`@param array<string, mixed> $params`) — `openUrl` renvoie l'URL de la session si elle est encore ouverte, `null` sinon ; c'est ce qui permet de réutiliser la session ouverte (une seule par devis, §5.4).
  - `final readonly class CheckoutSessionRef(public string $id, public string $url)`.
  - `final readonly class CheckoutSessionParams { build(Quote $quote, string $successUrl, string $cancelUrl): array }` — pure, sans I/O.
  - `StripeService implements CheckoutGateway` ; `createCheckoutSession()` et `addDepositInvoiceItem()` **supprimés** ; `getClient()` conservé (utilisé par `SubscriptionAdminController`). `openUrl` = `retrieve($id)` puis `status === 'open' ? url : null` (`null` aussi si Stripe répond « introuvable ») ; `expire` appelle `checkout->sessions->expire($id)` et ignore l'erreur si la session n'est plus ouverte.
  - `tests/Double/FakeCheckoutGateway implements CheckoutGateway` : `public array $created` (params reçus), `public array $expired` (ids), `public array $open` (id → url) ; `createSession` ajoute `cs_test_fake_{n}` → `https://checkout.test/{n}` dans `$open` ; `expire` le retire de `$open`.
  - `config/services_test.yaml` : `App\Service\Payment\CheckoutGateway: '@App\Tests\Double\FakeCheckoutGateway'` et le fake déclaré `public: true`.
- Contenu de `build()` : `mode=subscription`, `customer_email`, `client_reference_id = quote id`, `payment_method_collection=always`, `metadata` et `subscription_data.metadata` = `{quote_id, package}`, `success_url`, `cancel_url`, et `line_items` = [ligne mensuelle, ligne acompte] :
  - mensuel : `{price: stripeMonthlyPriceId, quantity: 1}` si `totalMonthlyCents === package.monthlyPriceCents` **et** price id non vide ; sinon `{price_data: {currency: 'cad', unit_amount: totalMonthlyCents, recurring: {interval: 'month'}, product_data: {name}}, quantity: 1}` avec `name` = « Abonnement mensuel {PACKAGE} » (fr) / « Monthly plan {PACKAGE} » (en).
  - acompte : `{price_data: {currency: 'cad', unit_amount: getDepositCents(), product_data: {name}}, quantity: 1}` avec `name` = « Acompte 50 % — création {PACKAGE} » (fr) / « 50% deposit — {PACKAGE} build » (en).

- [ ] **Step 1 : Tests qui échouent**

```php
public function testStandardMonthlyUsesPackagePriceId(): void      // line_items[0] === ['price' => 'price_std', 'quantity' => 1]
public function testCustomMonthlyUsesPriceData(): void             // monthly 5500 ≠ 4900 → price_data.unit_amount 5500, currency 'cad', recurring.interval 'month'
public function testMissingPriceIdFallsBackToPriceData(): void
public function testDepositIsOneTimeLineInCad(): void              // line_items[1].price_data : unit_amount 29950 pour 59900, pas de clé 'recurring'
public function testOddDepositRounding(): void                     // totalOneShot 59999 → unit_amount 30000
public function testMetadataAndUrls(): void                        // client_reference_id, metadata.quote_id, success/cancel transmis tels quels
public function testEnglishLabels(): void                          // locale en → '50% deposit — STANDARD build'
```

- [ ] **Step 2 : Vérifier l'échec** — `php bin/phpunit tests/Unit/Service/Payment` → FAIL.
- [ ] **Step 3 : Implémenter** les classes, adapter `StripeService`, ajouter le fake et `config/services_test.yaml`.
- [ ] **Step 4 : Vérifier** — `php bin/phpunit tests/Unit/Service/Payment` → PASS. (La suite complète peut échouer tant que les tâches 6/9/10 n'ont pas retiré les anciens appels : normal à ce stade, ne pas « réparer » en recréant les méthodes supprimées.)
- [ ] **Step 5 : Commit** — `fix(stripe): charge deposit as one-time checkout line; add CheckoutGateway`

---

### Task 4 : Service de paiement d'un devis signé

**Files :**
- Create : `src/Service/Quote/QuoteCheckoutService.php`, `src/Exception/PaymentLinkExpired.php`, `src/Exception/InvalidPaymentLink.php`
- Test : `tests/Unit/Service/Quote/QuoteCheckoutServiceTest.php`

**Interfaces :**
- Consumes : `CheckoutGateway`, `CheckoutSessionParams` (tâche 3), `PaymentLinkTokens::matches()`, `url()`, `now()` (tâche 2), `Quote::isPaymentLinkExpired()`, `clearCheckoutSession()` (tâche 1).
- Produces :
  - `final class PaymentLinkExpired extends \DomainException`, `final class InvalidPaymentLink extends \DomainException`.
  - Convention pour tous les services qui reçoivent un jeton brut (ici et tâche 8) : vérifier dans l'ordre **jeton** (`InvalidPaymentLink`) → **statut** (`InvalidQuoteTransition`) → **expiration** (`PaymentLinkExpired`).
  - `QuoteCheckoutService(CheckoutGateway $gateway, CheckoutSessionParams $params, PaymentLinkTokens $tokens, EntityManagerInterface $em, string $publicBaseUrl)` :
    - `checkoutUrl(Quote $quote, string $rawToken): string` — contrôles ci-dessus (statut attendu : `signed`) ; si une session est stockée et `openUrl()` renvoie une URL → la renvoyer ; sinon (aucune session, ou plus ouverte) → créer, stocker l'id, `flush`, renvoyer l'URL.
    - `cancelOpenSession(Quote $quote): void` — si id stocké : `expire` puis `clearCheckoutSession()` (sans flush, l'appelant flush).
  - URLs passées à `build()` : success = `{base}/devis/confirmation/{id}?locale={locale}` ; cancel = `PaymentLinkTokens::url($quote, $rawToken)`.

- [ ] **Step 1 : Tests qui échouent** (fake gateway de la tâche 3, `MockClock`, `EntityManagerInterface` mocké)

```php
public function testCreatesSessionForSignedQuote(): void            // created count 1, stripeCheckoutSessionId === 'cs_test_fake_1', URL renvoyée
public function testReusesOpenSession(): void                       // 2 appels → created count 1, même URL
public function testRecreatesWhenStoredSessionNoLongerOpen(): void  // id stocké absent de $open → created count 1 de plus
public function testRefusesWrongToken(): void                       // → InvalidPaymentLink, aucune session créée
public function testRefusesUnsignedQuote(): void                    // statut accepted → InvalidQuoteTransition
public function testRefusesExpiredLink(): void                      // → PaymentLinkExpired
public function testCancelOpenSessionExpiresAndClears(): void       // expired === ['cs_x'], id stocké null
public function testCancelUrlIsThePaymentPage(): void               // params cancel_url contient '/devis/paiement/' et 't='
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter.**
- [ ] **Step 4 : Vérifier** — `php bin/phpunit tests/Unit/Service` → PASS.
- [ ] **Step 5 : Commit** — `feat(quote): checkout service with single open session per quote`

---

### Task 5 : Courriels

**Files :**
- Modify : `src/Service/MailerService.php`, `templates/emails/quote_client{,_en}.{html,txt}.twig`, `templates/emails/quote_admin.{html,txt}.twig`
- Create : `templates/emails/quote_accepted{,_en}.{html,txt}.twig`, `quote_declined{,_en}.{html,txt}.twig`, `quote_signed_client{,_en}.{html,txt}.twig`, `quote_signed_admin.{html,txt}.twig`, `payment_unexpected_admin.{html,txt}.twig`
- Test : `tests/Unit/Service/MailerServiceTest.php`

**Interfaces :**
- Consumes : `QuoteSignature` (tâche 1), `QuoteStatus`.
- Produces (nouveau paramètre constructeur `string $publicBaseUrl`, déjà lié globalement) :
  - `sendQuoteAccepted(Quote $quote, string $paymentUrl): void`
  - `sendQuoteDeclined(Quote $quote): void`
  - `sendQuoteSignedToClient(Quote $quote, QuoteSignature $signature, string $pdfBytes, string $paymentUrl): void` — pièce jointe `devis-{8 premiers caractères de l'id}-signe.pdf` (EN : `quote-…-signed.pdf`), `application/pdf`.
  - `sendQuoteSignedToAdmin(Quote $quote, QuoteSignature $signature, string $pdfBytes): void`
  - `sendUnexpectedPaymentAlert(Quote $quote, QuoteStatus $previousStatus, ?string $sessionId, ?string $customerId, ?string $subscriptionId): void`
  - Le contexte Twig admin reçoit `adminUrl` = `{publicBaseUrl}/admin/quotes/{id}`.
- Sujets FR / EN :
  - accepté : « Votre devis est validé — rivierematthieu.com » / « Your quote is approved — rivierematthieu.com »
  - refusé : « Votre demande de devis — rivierematthieu.com » / « Your quote request — rivierematthieu.com »
  - signé client : « Votre devis signé — rivierematthieu.com » / « Your signed quote — rivierematthieu.com »
  - signé admin : « Devis signé — {PACKAGE} — {clientName} » ; alerte : « ⚠ Paiement inattendu — devis {8 car.} ».
- Contenu des gabarits : §5.5 de la spec. Reçu client réécrit : demande reçue, réponse sous 24 h ouvrées, montants **indicatifs**, aucun paiement demandé. Pied de courriel identique aux gabarits existants. Montants via `getDepositCents()` (plus de `totalOneShotCents / 200` dans `quote_admin`).

- [ ] **Step 1 : Tests qui échouent** — `MailerInterface` espion (classe anonyme qui stocke les `TemplatedEmail`)

```php
public function testAcceptedEmailIsLocalized(): void        // locale en → sujet EN, template 'emails/quote_accepted_en.html.twig', context paymentUrl
public function testSignedClientEmailAttachesPdf(): void    // 1 pièce jointe, nom 'devis-xxxxxxxx-signe.pdf', contentType 'application/pdf'
public function testAdminEmailsCarryAdminUrl(): void        // context['adminUrl'] === 'https://ex.test/admin/quotes/{id}'
public function testUnexpectedPaymentAlertGoesToAdmin(): void
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter** méthodes et gabarits.
- [ ] **Step 4 : Vérifier** — `php bin/phpunit tests/Unit/Service/MailerServiceTest.php` → PASS ; `php bin/console lint:twig templates/emails` → OK.
- [ ] **Step 5 : Commit** — `feat(mail): quote accepted/declined/signed emails and payment alert`

---

### Task 6 : Revue admin (accepter / modifier / refuser)

**Files :**
- Create : `src/Service/Quote/QuoteReviewService.php`, `src/Dto/AcceptQuoteRequest.php`, `src/Dto/DeclineQuoteRequest.php`
- Modify : `src/Controller/Admin/QuoteAdminController.php`, `src/Controller/Admin/DashboardController.php`
- Test : `tests/Unit/Service/Quote/QuoteReviewServiceTest.php`, `tests/Integration/Admin/QuoteAdminControllerTest.php`, `tests/Integration/Admin/AuthGuardTest.php`, `tests/Integration/Admin/HappyPathTest.php`

**Interfaces :**
- Consumes : tâches 1, 2, 4, 5 ; `PackageRepository::findOneBySlug()`.
- Produces :
  - `AcceptQuoteRequest` : `?PackageSlug $package` (`NotNull`), `int $totalOneShot` (`Positive`), `int $totalMonthly` (`Positive`), `?string $message` (`Length(max: 2000)`). Montants en **cents**.
  - `DeclineQuoteRequest` : `?string $message` (`Length(max: 2000)`).
  - `QuoteReviewService` :
    - `accept(Quote $quote, Package $package, int $oneShotCents, int $monthlyCents, ?string $message): void` — invalide la signature courante (`QuoteSignature::invalidate`), `QuoteCheckoutService::cancelOpenSession`, `PaymentLinkTokens::issue()`, `Quote::accept(...)`, `flush`, puis `sendQuoteAccepted($quote, $tokens->url($quote, $issued->raw))` ; échec d'envoi → `LoggerInterface::error`, pas d'exception.
    - `decline(Quote $quote, ?string $message): void` — `cancelOpenSession`, `Quote::decline`, `flush`, `sendQuoteDeclined` (échec loggé).
  - Routes (`#[IsGranted('ROLE_ADMIN')]` hérité) :
    - `POST /api/admin/quotes/{id}/accept` → 200 + détail du devis ; 400 champs invalides / forfait inactif ; 404 ; 409 `{"error": "Transition impossible depuis le statut X."}` sur `InvalidQuoteTransition`.
    - `POST /api/admin/quotes/{id}/decline` → mêmes codes.
    - `GET /api/admin/quotes/{id}/signatures/{signatureId}/pdf` → `BinaryFileResponse`/`Response` `application/pdf`, `Content-Disposition: attachment` ; 404 si inconnue ou fichier absent (lecture via `SignedQuoteArchive`, tâche 8 — **cette route est ajoutée dans la tâche 8**).
  - `show` ajoute : `adminMessage`, `acceptedAt`, `paymentLinkExpiresAt`, `paymentLinkExpired` (bool), `signatures: list<{id, signerName, signedAt, ip, invalidatedAt, current, hasPdf}>`. `list` ajoute `paymentLinkExpired`.
  - Dashboard : nouvelle clé `awaitingPayment` = `countAwaitingPayment()`.

- [ ] **Step 1 : Tests qui échouent**

```php
// QuoteReviewServiceTest (fakes : gateway, mailer espion, EM mocké, MockClock)
public function testAcceptIssuesTokenAndSendsLink(): void          // hash stocké === sha256(raw de l'URL envoyée)
public function testReacceptInvalidatesCurrentSignature(): void     // signature->getInvalidatedAt() !== null, statut accepted
public function testAcceptCancelsOpenSession(): void                // gateway expired contient l'ancien id
public function testMailFailureDoesNotThrow(): void
// QuoteAdminControllerTest (AdminWebTestCase)
public function testAcceptPendingQuote(): void                      // 200, status 'accepted', self::assertEmailCount(1)
public function testAcceptWithPackageChangeAndCustomAmounts(): void  // package 'standard', 69900 / 5500 persistés
public function testAcceptRejectsZeroAmount(): void                  // totalOneShot 0 → 400, fields.totalOneShot
public function testAcceptOnPaidQuoteIs409(): void
public function testDeclineSendsEmail(): void                        // status 'declined', 1 courriel
public function testShowExposesLinkState(): void                     // paymentLinkExpired false juste après acceptation
// AuthGuardTest : ajouter
yield 'POST quote accept'  => ['POST', '/api/admin/quotes/00000000-0000-0000-0000-000000000000/accept', []];
yield 'POST quote decline' => ['POST', '/api/admin/quotes/00000000-0000-0000-0000-000000000000/decline', []];
// HappyPathTest : ajouter 'awaitingPayment' à la liste des clés du dashboard
```

- [ ] **Step 2 : Vérifier l'échec** — `php bin/phpunit --filter 'QuoteReview|QuoteAdminController|AuthGuard|HappyPath'` → FAIL.
- [ ] **Step 3 : Implémenter** DTOs, service, routes, champs `show`/`list`, clé dashboard. Les devis de test sont créés dans le test (pas de fixtures) avec les packages des fixtures.
- [ ] **Step 4 : Vérifier** → PASS.
- [ ] **Step 5 : Commit** — `feat(admin): accept, modify or decline quotes`

---

### Task 7 : CGV en source unique

**Files :**
- Create : `config/legal/cgv.fr.json`, `config/legal/cgv.en.json`, `src/Service/Legal/CgvProvider.php`, `src/Service/Legal/Cgv.php`
- Modify : `assets/views/TermsView.vue`, `assets/locales/fr.json`, `assets/locales/en.json` (suppression de `terms.intro`, `terms.h1…h9`, `terms.p1…p9` ; `terms.eyebrow/title1/title2` restent), `vite.config.ts` (alias `@legal` → `./config/legal`), `tsconfig.json` (path `@legal/*`)
- Test : `tests/Unit/Service/Legal/CgvProviderTest.php`

**Interfaces :**
- Produces :
  - Format JSON : `{"version": "2026-11-28", "intro": "…", "sections": [{"title": "1. Objet", "body": "…"}, …]}` — contenu **repris tel quel** des locales actuelles (le texte de l'article 3 est réécrit en tâche 12), `{'@'}` remplacé par `@`.
  - `final readonly class Cgv(public string $version, public string $intro, public array $sections)` (`list<array{title: string, body: string}>`) + `plainText(): string` (titres et corps séparés par des lignes vides — sert au hash de contenu).
  - `CgvProvider(string $projectDir)` (`%kernel.project_dir%`) : `forLocale(string $locale): Cgv` (fallback `fr`), `currentVersion(): string`.
  - `TermsView.vue` : importe `@legal/cgv.fr.json` et `@legal/cgv.en.json`, choisit selon `locale` de `useI18n()`, rend `intro` + sections.

- [ ] **Step 1 : Tests qui échouent**

```php
public function testBothLocalesLoad(): void                // forLocale('fr') et ('en') : intro non vide, 9 sections
public function testLocalesShareVersionAndStructure(): void // même version, même nombre de sections
public function testUnknownLocaleFallsBackToFrench(): void
public function testPlainTextContainsEveryTitle(): void
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter** fichiers JSON, provider, alias, vue.
- [ ] **Step 4 : Vérifier** — `php bin/phpunit tests/Unit/Service/Legal` → PASS ; `npm run type-check` → OK ; `npm run build` → OK ; ouvrir `/cgv` en FR et EN (`npm run dev` + serveur) : texte identique à avant.
- [ ] **Step 5 : Commit** — `refactor(legal): single CGV source readable by back and front`

---

### Task 8 : Signature électronique, PDF et archivage

**Files :**
- Create : `src/Service/Quote/QuoteSignatureService.php`, `src/Service/Quote/SignatureImage.php`, `src/Service/Pdf/SignedQuotePdfRenderer.php`, `src/Service/Pdf/SignedQuoteArchive.php`, `templates/pdf/signed_quote.html.twig`
- Modify : `composer.json` (`dompdf/dompdf: ^3.0`), `config/services.yaml` (paramètre `app.signed_quotes_dir: '%env(default:app.signed_quotes_dir_default:SIGNED_QUOTES_DIR)%'` avec `app.signed_quotes_dir_default: '%kernel.project_dir%/var/signed-quotes'`, bind `string $signedQuotesDir`), `.env` (`SIGNED_QUOTES_DIR=` commenté documenté), `src/Controller/Admin/QuoteAdminController.php` (route PDF, cf. tâche 6), `deploy.sh` (`--exclude='/var/signed-quotes/'` à côté de `/var/cache/*`), `CLAUDE.md` (règle Twig §5.10 + mention du dossier d'archives), `docs/DEPLOY.md` (dossier à sauvegarder, à créer avec droits d'écriture)
- Test : `tests/Unit/Service/Quote/SignatureImageTest.php`, `tests/Unit/Service/Pdf/SignedQuoteArchiveTest.php`, `tests/Unit/Service/Pdf/SignedQuotePdfRendererTest.php`, `tests/Unit/Service/Quote/QuoteSignatureServiceTest.php`

**Interfaces :**
- Consumes : tâches 1, 2, 5, 7.
- Produces :
  - `SignatureImage::fromDataUrl(string $dataUrl): string` (renvoie le base64) — exige le préfixe `data:image/png;base64,`, base64 strict, octets décodés commençant par `\x89PNG\r\n\x1a\n`, taille décodée ≤ **200 000** octets ; sinon `\InvalidArgumentException`.
  - `SignedQuoteArchive(string $signedQuotesDir)` : `store(Quote $quote, string $bytes): string` — crée le dossier (0750) si absent, nom `{quoteId}-{YmdHis}-{8 hex aléatoires}.pdf`, ouverture en mode `'x'` (jamais d'écrasement), renvoie le nom relatif ; `read(string $relativePath): string` — refuse tout chemin contenant `/` ou `..` ; `exists(string $relativePath): bool`.
  - `SignedQuotePdfRenderer(Environment $twig)` : `render(Quote $quote, QuoteSignature $signature, Cgv $cgv): string` — Twig `pdf/signed_quote.html.twig` → Dompdf (`isRemoteEnabled=false`, police `DejaVu Sans` pour les accents, format Letter portrait), renvoie les octets. Contenu du gabarit : §5.8 (en-tête + identité légale, devis, montants via `getDepositCents()`, mention TPS/TVQ, message, brief, CGV en annexe, bloc de preuve avec image `data:image/png;base64,…`, nom, date en `America/Toronto`, IP, UA, e-mail, `contentHash`). Libellés FR ou EN selon `quote.locale` (dictionnaire passé dans le contexte Twig par le renderer).
  - `QuoteSignatureService` : `sign(Quote $quote, string $rawToken, string $signerName, bool $accepted, string $signatureDataUrl, string $ip, string $userAgent): QuoteSignature` — ordre : contrôles jeton → statut (`accepted`) → expiration (convention de la tâche 4), puis `$accepted === true` et `trim($signerName)` de 2 à 128 caractères (sinon `\InvalidArgumentException`), `SignatureImage::fromDataUrl`, `contentHash` = `hash('sha256', json_encode([...], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))` sur `{quoteId, package, maxPages, totalOneShot, totalMonthly, deposit, adminMessage, clientName, clientEmail, signerName, locale, cgvVersion, cgvText}`, persiste la `QuoteSignature`, rend le PDF, `store`, `attachPdf(path, hash('sha256', $bytes))`, `markSigned()`, `flush`, puis les deux courriels (échec loggé, sans exception).

- [ ] **Step 1 : Tests qui échouent**

```php
// SignatureImageTest
public function testAcceptsSmallPng(): void
public function testRejectsJpegDataUrl(): void           // 'data:image/jpeg;base64,…' → InvalidArgumentException
public function testRejectsNonPngBytes(): void           // préfixe png mais octets 'hello'
public function testRejectsOversizedImage(): void        // 200 001 octets
public function testRejectsEmptyString(): void
// SignedQuoteArchiveTest (dossier sys_get_temp_dir() unique, nettoyé en tearDown)
public function testStoreThenRead(): void
public function testTwoStoresNeverOverwrite(): void      // deux noms différents, deux fichiers
public function testReadRejectsTraversal(): void         // '../x.pdf' → InvalidArgumentException
// SignedQuotePdfRendererTest (Twig réel via KernelTestCase)
public function testRendersPdfWithAccentsAndLongUserAgent(): void  // nom 'Élodie Bérubé-Gagnon', UA 600 car. → str_starts_with($bytes, '%PDF')
public function testRendersEnglish(): void
// QuoteSignatureServiceTest (KernelTestCase + DAMA, archive dans un dossier temporaire)
public function testSignStoresProofPdfAndStatus(): void  // statut signed, pdfPath non nul, pdfSha256 === hash du fichier, 2 courriels
public function testSecondSignIsRefused(): void          // 2ᵉ appel → InvalidQuoteTransition, 1 seule QuoteSignature
public function testExpiredLinkIsRefused(): void
public function testWrongTokenIsRefused(): void          // InvalidPaymentLink
public function testUncheckedBoxIsRefused(): void
```

- [ ] **Step 2 : Vérifier l'échec** — `composer require dompdf/dompdf:^3.0` puis `php bin/phpunit tests/Unit/Service/Quote tests/Unit/Service/Pdf` → FAIL.
- [ ] **Step 3 : Implémenter** services, gabarit, paramètre, route admin PDF (404 si signature d'un autre devis), exclusion `deploy.sh`, docs.
- [ ] **Step 4 : Vérifier** → PASS ; `php bin/console lint:twig templates/pdf` → OK ; `./deploy.sh --dry-run` ne liste aucune suppression sous `var/signed-quotes/` ; ouvrir à la main un PDF généré par le test de rendu (l'écrire temporairement dans le scratchpad) et vérifier accents, montants et bloc de preuve.
- [ ] **Step 5 : Commit** — `feat(quote): electronic signature with archived signed PDF`

---

### Task 9 : API publique du devis

**Files :**
- Modify : `src/Controller/Api/QuoteController.php`, `config/packages/framework.yaml` (limiteur `quote_payment` : token_bucket, 30 / heure ; `when@test` : limites `quote` et `quote_payment` à 1000), `config/services.yaml` (argument `$quotePaymentLimiter: '@limiter.quote_payment'`)
- Create : `src/Util/EmailMasker.php`
- Test : `tests/Unit/Util/EmailMaskerTest.php`, `tests/Integration/Api/QuoteControllerTest.php`

**Interfaces :**
- Consumes : tâches 1, 2, 4, 7, 8.
- Produces :
  - `EmailMasker::mask(string $email): string` — premier caractère + `•••` + `@domaine` (`jean.dupont@gmail.com` → `j•••@gmail.com` ; chaîne sans `@` → `•••`).
  - `POST /api/quotes` → **201** `{id, status: 'pending'}` ; plus aucun appel Stripe ; reçu client + notification admin.
  - `GET /api/quotes/{id}` → `{id, status, maskedEmail}` uniquement.
  - `GET /api/quotes/{id}/payment?t=` → 200 :
    `{id, status, expired, locale, clientName, package: {slug, name, maxPages}, totalOneShot, totalMonthly, deposit, dueNow, adminMessage, expiresAt, cgvVersion, signature: null | {signerName, signedAt}}` (`dueNow = deposit + totalMonthly`) ; 404 `{"error": "link_invalid"}` si id inconnu **ou** jeton faux (même réponse).
  - `POST /api/quotes/{id}/sign` body `{t, signerName, accepted, signature}` → 200 (même forme que `payment`) ; 400 `{"error": "invalid_signature"}` (`\InvalidArgumentException`) ; 404 `link_invalid` ; 410 `{"error": "link_expired"}` ; 409 `{"error": "not_signable", "status": …}`.
  - `POST /api/quotes/{id}/checkout` body `{t}` → 200 `{checkoutUrl}` ; 404 / 410 / 409 `{"error": "not_payable", "status": …}`.
  - `GET /api/quotes/{id}/signed-pdf?t=` → PDF de la signature **courante** ; 404 sinon.
  - Toutes les routes `payment|sign|checkout|signed-pdf` consomment le limiteur `quote_payment` (429 si dépassé).

- [ ] **Step 1 : Tests qui échouent**

```php
// EmailMaskerTest
public function testMasksLocalPart(): void       // 'jean.dupont@gmail.com' → 'j•••@gmail.com'
public function testHandlesMissingAt(): void
// QuoteControllerTest (WebTestCase + DAMA ; devis préparés via les services réels ; FakeCheckoutGateway récupéré dans le conteneur)
public function testCreateQuoteNoLongerCallsStripe(): void        // 201, status 'pending', fake->created vide, pas de checkoutUrl
public function testShowReturnsNoPersonalData(): void             // clés exactes ['id','status','maskedEmail']
public function testPaymentWithValidToken(): void                 // 200, dueNow === deposit + totalMonthly
public function testPaymentWithOddAmountRoundsLikeStripe(): void  // création 59999 → deposit 30000
public function testPaymentWithWrongTokenIs404(): void
public function testOldTokenAfterRevalidationIs404(): void        // accepter, garder raw1, ré-accepter → raw1 → 404 link_invalid
public function testSignThenCheckout(): void                      // sign 200 status 'signed' ; checkout 200 checkoutUrl 'https://checkout.test/1'
public function testDoubleSignIs409(): void
public function testEmptySignatureIs400(): void                   // signature '' → 400 invalid_signature
public function testCheckoutBeforeSignatureIs409(): void
public function testExpiredLinkIs410(): void                      // expiration forcée dans le passé en base
public function testSignedPdfDownload(): void                     // 200, Content-Type application/pdf ; mauvais jeton → 404
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter** — mapping exceptions → codes HTTP dans le controller (`InvalidPaymentLink` → 404, `PaymentLinkExpired` → 410, `InvalidQuoteTransition` → 409, `\InvalidArgumentException` → 400), aucune logique métier dedans ; pour `payment` et `signed-pdf` (lecture seule), le controller vérifie le jeton avec `PaymentLinkTokens::matches()`.
- [ ] **Step 4 : Vérifier** — `php bin/phpunit` (suite complète) → PASS.
- [ ] **Step 5 : Commit** — `feat(api): public quote payment, sign and checkout endpoints`

---

### Task 10 : Webhook Stripe

**Files :**
- Modify : `src/Controller/StripeWebhookController.php`
- Test : `tests/Integration/StripeWebhookControllerTest.php`

**Interfaces :**
- Consumes : `QuoteRepository::findByCheckoutSession()`, `findByClientReference()` (tâche 1), `MailerService::sendUnexpectedPaymentAlert()` (tâche 5).
- Produces : `onCheckoutCompleted` — recherche par id de session, sinon par `client_reference_id`, sinon par `metadata.quote_id` ; mémorise le statut précédent ; enregistre statut `deposit_paid`, subscription, customer (comportement actuel) ; **supprime** l'ajout d'`InvoiceItem` ; si statut précédent ≠ `signed` → `LoggerInterface::warning` + `sendUnexpectedPaymentAlert` (échec loggé). `onSubscriptionCreated` et `onInvoiceFailed` inchangés.

- [ ] **Step 1 : Tests qui échouent** — en-tête signé construit dans le test : `t={time}`, `v1=hash_hmac('sha256', "{time}.{payload}", $secret)` avec `$secret = static::getContainer()->getParameter('app.stripe.webhook_secret')`

```php
public function testSignedQuoteBecomesDepositPaidWithoutAlert(): void   // statut deposit_paid, assertEmailCount(0)
public function testPendingQuotePaymentIsRecordedWithAlert(): void      // statut deposit_paid, 1 courriel à l'admin
public function testFallbackOnClientReferenceId(): void                 // session inconnue, client_reference_id = id → trouvé
public function testInvalidSignatureIs400(): void
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter.**
- [ ] **Step 4 : Vérifier** — `php bin/phpunit` → PASS.
- [ ] **Step 5 : Commit** — `feat(stripe): alert on unexpected payments, drop deposit invoice item`

---

### Task 11 : Front public — demande, confirmation, page « Votre devis »

**Files :**
- Modify : `assets/types/index.ts`, `assets/stores/quote.ts`, `assets/views/QuoteView.vue`, `assets/views/QuoteConfirmationView.vue`, `assets/router/index.ts`, `assets/locales/fr.json`, `assets/locales/en.json`, `src/Controller/SpaController.php`, `src/DataFixtures/AppFixtures.php`
- Create : `assets/components/atoms/UiSignaturePad.vue`, `assets/views/QuotePaymentView.vue`, `assets/api/quotePayment.ts`, `tests/e2e/quote.spec.ts`
- Test : `assets/stores/__tests__/quote.test.ts`, `assets/components/atoms/__tests__/UiSignaturePad.test.ts`, `assets/api/__tests__/quotePayment.test.ts`

**Interfaces :**
- Consumes : routes de la tâche 9.
- Produces :
  - Types : `QuoteStatus = 'pending' | 'accepted' | 'signed' | 'deposit_paid' | 'active' | 'declined' | 'cancelled'` (remplace l'union inline) ; `QuoteCreatedResponse = {id: string; status: 'pending'}` ; `QuoteSummary` public = `{id; status: QuoteStatus; maskedEmail: string}` ; `QuotePaymentView` (forme de `GET …/payment`).
  - Store : `submit(): Promise<{ ok: boolean; id?: string; error?: string }>`.
  - `quotePayment.ts` : `fetchPayment(id, token)`, `signQuote(id, token, {signerName, accepted, signature})`, `startCheckout(id, token)` — renvoient `ApiResult<…>` ; `paymentErrorKey(error: string | undefined, status?: number): string` → clé i18n `payment.errors.{linkInvalid|linkExpired|notSignable|notPayable|invalidSignature|generic}`.
  - `UiSignaturePad.vue` (atom, aucun autre composant) : props `{ label: string; clearLabel: string }`, `v-model: string` (data URL PNG, `''` si vide), canvas pointer events, `touch-action: none`, ratio `devicePixelRatio`, bouton « effacer » qui émet `''`, `aria-label` = `label`. Couleurs du trait via `getComputedStyle(...).getPropertyValue('--color-text')`.
  - Route `{ path: '/devis/paiement/:id', name: 'quote-payment', component: QuotePaymentView, meta: { titleKey: 'payment.title' } }` + clé `'quote-payment': '/devis/paiement'` dans la table de `localePath`.
  - `QuoteView` étape 4 : bloc montants indicatifs (`quote.estimateLabel`, `quote.estimateNotice`), bouton `quote.submit` = « Envoyer ma demande » / « Send my request » ; succès → `router.push({ name: 'quote-confirmation', params: { id } })`.
  - `QuoteConfirmationView` : affiche `maskedEmail` ; textes `pending` = demande reçue.
  - `QuotePaymentView` : lit `id` et `?t=` ; états de §5.6 ; signature (case, nom pré-rempli, `UiSignaturePad`, bouton désactivé tant qu'un des trois manque) ; état signé : lien PDF `/api/quotes/{id}/signed-pdf?t=…` + bouton paiement → `window.location.href = checkoutUrl`.
  - `SpaController` : `<meta name="robots" content="noindex, nofollow">` pour les chemins commençant par `/devis/paiement/` et `/devis/confirmation/` ; sous-titre OG de `/devis` sans mention de paiement Stripe.
  - Fixtures (envs `dev` **et** `test`, jamais `prod`) : `AppFixtures::E2E_QUOTE_FR = '01938a00-0000-7000-8000-00000000e2f1'`, `E2E_QUOTE_EN = '01938a00-0000-7000-8000-00000000e2e1'`, `E2E_TOKEN = 'e2e-token-0123456789abcdefghijklmnopqrstuv'` ; deux devis `accepted` (fr / en) via `Quote::accept()` avec `hash('sha256', E2E_TOKEN)` et expiration +30 j ; id forcé par réflexion.
  - Clés i18n `payment.*` (fr + en) : titre, états, libellés montants (`deposit`, `firstMonth`, `dueNow`, `expiresOn`), `checkbox`, `signerName`, `signatureLabel`, `clear`, `sign`, `signedOn`, `downloadPdf`, `pay`, `errors.*`.

- [ ] **Step 1 : Tests qui échouent**

```ts
// quote.test.ts — remplacer le test checkoutUrl
it('returns the quote id on successful submit', …)          // res.ok === true, res.id === 'abc'
// quotePayment.test.ts
it('maps 410 to linkExpired', …)                             // paymentErrorKey('link_expired', 410) === 'payment.errors.linkExpired'
it('maps unknown errors to generic', …)
// UiSignaturePad.test.ts (stub HTMLCanvasElement.prototype.getContext / toDataURL)
it('emits a PNG data URL after a stroke', …)                 // pointerdown + pointermove + pointerup → emitted value starts with 'data:image/png'
it('emits an empty string on clear', …)
it('has touch-action none to prevent scrolling while drawing', …)
```

```ts
// tests/e2e/quote.spec.ts — FR puis EN (localStorage 'mriviere.locale')
test('FR: submitting a request shows the received page without Stripe', …)  // /devis?pkg=standard → étapes → « Envoyer ma demande » → URL /devis/confirmation/ ; aucune requête vers checkout.stripe.com
test('FR: accepted quote can be signed, then the pay button appears', …)    // /devis/paiement/{E2E_QUOTE_FR}?t={E2E_TOKEN} → case, tracé souris sur le canvas, « Signer » → bouton « Payer l'acompte » visible
test('EN: …', …)                                                             // mêmes parcours avec E2E_QUOTE_EN
test('wrong token shows the invalid-link state', …)
```

- [ ] **Step 2 : Vérifier l'échec** — `npm test` → FAIL.
- [ ] **Step 3 : Implémenter** types, store, API, atom, vues, route, SpaController, fixtures, clés i18n FR + EN.
- [ ] **Step 4 : Vérifier** — `npm test` → PASS ; `npm run type-check` → OK ; `php bin/console doctrine:fixtures:load --no-interaction --env=test` puis `npm run build`, serveur prod (`CLAUDE.md`), `npx playwright test` → PASS ; contrôle visuel à 375 px de large de `/devis/paiement/…` (signature au doigt simulée, pas de défilement horizontal).
- [ ] **Step 5 : Commit** — `feat(front): quote request flow and signing page`

---

### Task 12 : Front admin

**Files :**
- Modify : `assets/views/admin/QuoteDetailView.vue`, `assets/views/admin/QuotesView.vue`, `assets/views/admin/DashboardView.vue`
- Create : `assets/utils/money.ts`
- Test : `assets/utils/__tests__/money.test.ts`

**Interfaces :**
- Consumes : routes admin de la tâche 6 et route PDF de la tâche 8 ; `usePackagesStore()` (prix standards pour le pré-remplissage).
- Produces :
  - `dollarsToCents(input: string): number | null` — accepte `1299`, `1 299,50`, `1299.50`, `1 299,50 $` → `129950` ; `null` si vide, négatif, zéro ou non numérique. `centsToDollarsInput(cents: number): string` → `'1299,50'` (`'1299'` si rond).
  - `QuoteDetailView` : panneau §5.6 (formulaire forfait / création / mensuel / message ; changer de forfait pré-remplit les montants standards ; « Accepter » ; « Refuser » avec message + `confirm()` ; avertissement si statut `signed` ; dates d'acceptation / expiration / « expiré » ; liste des signatures avec lien `<a :href="`/api/admin/quotes/${id}/signatures/${s.id}/pdf`">` quand `hasPdf`) ; erreurs API affichées.
  - `QuotesView` : libellés `accepted` = « Accepté — attente signature », `signed` = « Signé — attente paiement », `pending` = « À examiner » ; options de filtre ; badge « lien expiré » si `paymentLinkExpired`.
  - `DashboardView` : carte « Acceptés / signés en attente de paiement » (`awaitingPayment`) ; libellé de `pendingQuotes` = « Devis à examiner ».

- [ ] **Step 1 : Tests qui échouent**

```ts
it.each([['1299', 129900], ['1 299,50', 129950], ['1299.50', 129950], ['1 299,50 $', 129950]])('parses %s', …)
it.each(['', '0', '-5', 'abc'])('rejects %s', …)          // null
it('formats cents for inputs', …)                         // 129950 → '1299,50' ; 129900 → '1299'
```

- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Implémenter.**
- [ ] **Step 4 : Vérifier** — `npm test` et `npm run type-check` → PASS ; à la main (serveur dev + fixtures dev) : accepter un devis en changeant de forfait, refuser un autre, vérifier les statuts dans la liste et le compteur du dashboard.
- [ ] **Step 5 : Commit** — `feat(admin): quote review panel, statuses and awaiting-payment counter`

---

### Task 13 : Textes du site et documentation

**Files :**
- Modify : `assets/locales/fr.json`, `assets/locales/en.json`, `config/legal/cgv.fr.json`, `config/legal/cgv.en.json`, `CLAUDE.md`, `docs/STRIPE.md`, `docs/STATUS.md`

**Interfaces :** aucune (contenu).

- [ ] **Step 1 : Lister les occurrences** — `grep -n -i "acompte\|stripe\|immédiat\|à la commande\|deposit\|immediately" assets/locales/*.json config/legal/*.json` ; chaque occurrence qui annonce un paiement immédiat ou une facturation fausse est corrigée selon §5.7 : paiement **après validation et signature du devis** ; acompte 50 % + premier mois payés ensemble ; mensualités à la date anniversaire ; solde à la livraison. Au minimum : `metaDeposit`, `ctaCardQuoteDelay`, `faq5A`, `quote.*` restants, `confirm.*`, article 3 des CGV (FR + EN). Incrémenter `version` des deux fichiers CGV à la même valeur (`2026-11-28.1` ou date du jour).
- [ ] **Step 2 : Documentation** — `CLAUDE.md` : périmètre « Devis structuré » (nouveau parcours), section Stripe (acompte en ligne ponctuelle, plus d'`InvoiceItem`, mensuel au paiement), modèle de données (`Quote` nouveaux champs, `QuoteSignature`), source des CGV ; `docs/STRIPE.md` : corriger l'explication de l'acompte et la procédure de test ; `docs/STATUS.md` : entrée datée 2026-11-28.
- [ ] **Step 3 : Vérifier** — `npm test`, `npm run type-check`, `php bin/phpunit tests/Unit/Service/Legal` → PASS ; parité des clés FR/EN : `node -e "const f=require('./assets/locales/fr.json'),e=require('./assets/locales/en.json');const k=o=>Object.entries(o).flatMap(([a,v])=>typeof v==='object'?k(v).map(b=>a+'.'+b):[a]);const a=new Set(k(f)),b=new Set(k(e));console.log([...a].filter(x=>!b.has(x)),[...b].filter(x=>!a.has(x)))"` → `[] []`.
- [ ] **Step 4 : Commit** — `docs: align site copy, CGV and docs with validated-quote flow`

---

### Task 14 : Vérification Stripe en mode test (Matthieu, manuel)

Non automatisable sans clés Stripe ; à faire par Matthieu avant la mise en production (§5.4, « vérification obligatoire »).

- [ ] **Step 1** — `.env.local` avec clés **test** Stripe ; `stripe listen --forward-to localhost:8000/stripe/webhook` ; serveur + Vite lancés.
- [ ] **Step 2** — Envoyer une demande STARTER, l'accepter dans l'admin en passant à STANDARD avec un mensuel sur mesure (ex. 55 $), ouvrir le lien reçu (courriel visible dans le profiler ou le DSN de dev), signer, payer avec `4242 4242 4242 4242`.
- [ ] **Step 3** — Dashboard Stripe test : la **première facture** contient « Acompte 50 % — création STANDARD » + « Abonnement mensuel STANDARD » 55 $ ; l'abonnement est à 55 $/mois ; avancer l'horloge de test (Test clocks) d'un mois : la deuxième facture ne contient que 55 $.
- [ ] **Step 4** — Vérifier le PDF signé (pièce jointe et téléchargement admin) et sa relecture des CGV par un juriste si souhaité (§7 de la spec).

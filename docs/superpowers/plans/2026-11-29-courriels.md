# Refonte visuelle des courriels — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** un gabarit Inky commun, aux couleurs de la marque avec le logo intégré, pour les 13 courriels HTML du site, validé d'abord sur un vrai courriel de test.

**Architecture :** `templates/emails/_layout.html.twig` applique `inky_to_html|inline_css` à un squelette Inky (bandeau Navy + logo CID, carte blanche, pied de page légal) ; chaque courriel `*.html.twig` l'étend et ne remplit que ses blocs. Une commande `app:mail:preview` envoie n'importe quel courriel avec des données d'exemple en mémoire.

**Tech Stack :** Symfony 8.2 Mailer (`TemplatedEmail`, `email.image()`), Twig 3.31, `twig/inky-extra` + `twig/cssinliner-extra`, Foundation for Emails CSS (MIT), PHPUnit 11.

**Spec :** `docs/superpowers/specs/2026-11-29-courriels-design.md`

## Global Constraints

- Couleurs : Navy `#0F2A5F` (bandeau), Cobalt `#2B5BD7` (bouton, liens), Ink `#0A0E1A` (texte), Paper `#FAFAF7` (fond). Gris secondaire autorisé pour le pied de page.
- Logo : `public/img/mriviere-wordmark-dark-180.png` (720×180, version claire), intégré via `email.image('@images/mriviere-wordmark-dark-180.png')`, affiché en 240×60, `alt="Matthieu Rivière — Studio de développement web"`.
- Textes des courriels **inchangés** ; fichiers `.txt.twig` **inchangés**.
- Montants via le filtre `cad` ; jamais de France / RGPD / EUR.
- Chaque courriel HTML rendu (styles inlinés, sans les pièces jointes) **< 90 000 octets** (troncature Gmail à 102 Ko).
- Twig uniquement dans `templates/emails/` et `templates/pdf/`.
- Ne jamais lancer `doctrine:fixtures:load` sans `--append` ; l'environnement de test réutilise la base de dev.

## Review Focus

1. **Lien de paiement intact** dans le courriel « devis validé » après inlining (même URL, jeton compris) — test dans la tâche 2.
2. **Taille < 90 Ko** de chaque gabarit rendu — test dans les tâches 1 et 2.
3. **Logo réellement intégré** (une pièce jointe inline `image/png` référencée en `cid:`) — test dans la tâche 1.
4. **Caractères accentués et espaces insécables** préservés après inlining (« Création : 1 199 $ CAD ») — test dans la tâche 1.
5. **Rendu dans les vraies messageries** (Gmail web/mobile, mode sombre, Outlook) — vérification manuelle de Matthieu sur le courriel de test (tâche 1, étape finale) ; non automatisable.

---

### Task 1 : Gabarit commun + courriel « demande reçue » (FR) + commande d'aperçu

**Files :**
- Modify : `composer.json`, `composer.lock`, `config/packages/twig.yaml` (chemins `%kernel.project_dir%/public/img: images` et `%kernel.project_dir%/templates/emails/styles: styles`), `templates/emails/quote_client.html.twig`, `tests/Unit/Service/MailerServiceTest.php`
- Create : `templates/emails/_layout.html.twig`, `templates/emails/styles/foundation-emails.css` (Foundation for Emails 2.x, en-tête de licence MIT conservé), `templates/emails/styles/brand.css`, `src/Command/MailPreviewCommand.php`, `tests/Integration/Command/MailPreviewCommandTest.php`

**Interfaces :**
- Produces :
  - `_layout.html.twig` — blocs : `title` (texte du `<title>` et du titre), `preheader` (texte d'aperçu masqué), `content` (corps), `cta` (bouton facultatif : vide par défaut), `footer` (pied par défaut : signature + coordonnées + adresse + NEQ). Variable facultative `lang` (`fr` par défaut). Le layout encadre tout dans `{% apply inky_to_html|inline_css(source('@styles/foundation-emails.css'), source('@styles/brand.css')) %}`.
  - Macro ou bloc réutilisable pour un bouton Cobalt Inky (`<button href="…">`) et pour une « carte de montants » (lignes libellé / valeur).
  - `app:mail:preview <type> <to> [--locale=fr|en]` — `type` ∈ `receipt|accepted|declined|signed-client|admin-quote|signed-admin|payment-alert|contact|callback` ; construit en mémoire (non persistés) un forfait STANDARD, un devis (client = `<to>` pour les types client), une signature et un PDF factice, puis appelle la méthode existante de `MailerService`. Les types admin partent vers `ADMIN_EMAIL` (comportement actuel). Affiche le type, la langue et le destinataire.

- [ ] **Step 1 : Installer** `composer require twig/inky-extra twig/cssinliner-extra` ; `composer audit` → aucune alerte.
- [ ] **Step 2 : Tests qui échouent** — dans `MailerServiceTest`, remplacer l'`Environment` nu par le Twig du kernel (ou ajouter `InkyExtension`, `CssInlinerExtension`, les espaces de noms `@images`/`@styles` et une variable `email` = `new WrappedTemplatedEmail($twig, new TemplatedEmail())`) :

```php
public function testReceiptUsesTheBrandLayout(): void
// rendu emails/quote_client.html.twig : contient '#0F2A5F', 'cid:' (logo intégré), 'Votre demande', '1 199 $ CAD' si le forfait d'exemple est à 119900
public function testReceiptEmbedsTheLogo(): void
// sendQuoteClientReceipt via le MailerInterface espion → 1 pièce jointe inline (disposition inline, image/png)
public function testRenderedHtmlStaysUnderGmailClipLimit(): void
// strlen(rendu quote_client.html.twig) < 90000
```
  `MailPreviewCommandTest` : `testSendsTheReceiptToTheGivenAddress` (1 courriel, destinataire = argument, aucun devis persisté) ; `testRejectsAnUnknownType` (FAILURE).
- [ ] **Step 3 : Vérifier l'échec** — `php bin/phpunit tests/Unit/Service/MailerServiceTest.php` puis `php bin/phpunit tests/Integration/Command/MailPreviewCommandTest.php` → FAIL.
- [ ] **Step 4 : Implémenter** layout, CSS de marque, `quote_client.html.twig` (FR) sur le layout, commande d'aperçu. Les autres gabarits restent tels quels (ils doivent continuer à rendre : la suite existante doit passer).
- [ ] **Step 5 : Vérifier** — `php bin/phpunit` (suite complète) → PASS ; `php bin/console lint:twig templates/emails` → OK.
- [ ] **Step 6 : Commit** — `feat(mail): branded Inky layout, receipt email and app:mail:preview`
- [ ] **Step 7 : Déployer et envoyer l'aperçu** — `./deploy.sh` ; sur le serveur : `php bin/console app:mail:preview receipt contact@rivierematthieu.com --env=prod`. **Point d'arrêt : attendre le retour de Matthieu** (rendu Gmail web/mobile, mode sombre). Ses retouches éventuelles sont appliquées au layout avant la tâche 2.

### Task 2 : Les 12 autres courriels sur le gabarit

**Files :**
- Modify : `templates/emails/quote_client_en.html.twig`, `quote_accepted{,_en}.html.twig`, `quote_declined{,_en}.html.twig`, `quote_signed_client{,_en}.html.twig`, `quote_admin.html.twig`, `quote_signed_admin.html.twig`, `payment_unexpected_admin.html.twig`, `contact_admin.html.twig`, `callback_admin.html.twig`, `tests/Unit/Service/MailerServiceTest.php`

**Interfaces :**
- Consumes : `_layout.html.twig` et ses blocs/macros (tâche 1). Courriels EN : `lang` = `en`, pied de page EN (mêmes coordonnées).
- Boutons : « devis validé » → `paymentUrl` (« Voir et signer mon devis » / « View and sign my quote ») ; « devis signé » client → `paymentUrl` (« Payer l'acompte » / « Pay the deposit ») ; admin → `adminUrl` (« Ouvrir dans l'admin »). Textes existants conservés, seuls les libellés de bouton sont ajoutés.

- [ ] **Step 1 : Tests qui échouent**

```php
public function testEveryHtmlEmailUsesTheLayoutAndStaysSmall(): void
// pour chaque templates/emails/*.html.twig sauf _layout : contient '#0F2A5F' et 'cid:' ; strlen < 90000
public function testAcceptedEmailKeepsThePaymentLinkIntact(): void
// rendu quote_accepted.html.twig avec paymentUrl 'https://ex.test/devis/paiement/abc?t=TOKEN_123&locale=fr' → href exact présent
```
- [ ] **Step 2 : Vérifier l'échec** → FAIL.
- [ ] **Step 3 : Migrer** les 12 gabarits sur le layout (contenu et textes repris tels quels).
- [ ] **Step 4 : Vérifier** — `php bin/phpunit` → PASS ; `php bin/console lint:twig templates/emails` → OK.
- [ ] **Step 5 : Commit** — `feat(mail): all emails on the branded layout`
- [ ] **Step 6 : Déployer, pousser, envoyer un aperçu de chaque type** à `contact@rivierematthieu.com` (`app:mail:preview <type> … --locale=fr`, plus `accepted` en `en`) ; vérifier la CI GitHub.

# Refonte visuelle des courriels — conception courte

Date : 2026-11-29 · Statut : à valider par Matthieu

## Intention

Les courriels du site sont des pages presque brutes (texte noir, encadré gris, aucun logo). Matthieu veut qu'ils ressemblent au site : couleurs de la marque (bleu, blanc, noir) et logo. Un client reçoit 3 à 4 courriels pendant le parcours (demande reçue, devis validé, devis signé ou refusé) : ils doivent être cohérents et inspirer confiance.

## Objectifs

- Un **gabarit commun** utilisé par les **13 courriels HTML** (choix C) : 4 courriels client × FR/EN (reçu, validé, refusé, signé) + 5 courriels admin FR (nouvelle demande, devis signé, paiement inattendu, contact, rappel).
- Charte : bandeau d'en-tête **Navy `#0F2A5F`** avec le **logo en version claire** ; carte de contenu blanche sur fond **Paper `#FAFAF7`** ; texte **Ink `#0A0E1A`** ; bouton d'action **Cobalt `#2B5BD7`** ; pied de page avec coordonnées et mentions légales québécoises (NEQ, adresse, « TPS/TVQ non applicable » là où il y a des montants).
- **Textes inchangés** (seule la mise en forme change) ; versions texte brut (`.txt.twig`) inchangées.

## Non-objectifs

- Réécrire les textes, ajouter du marketing, du suivi d'ouverture/clics.
- Polices web (Bricolage, Inter) : la plupart des messageries les ignorent ; pile de polices système.
- Variante dédiée au mode sombre au-delà de la robustesse (voir anti-objectifs).

## Anti-objectifs

- Logo invisible (mode sombre, images bloquées).
- Mise en page cassée dans Outlook (bureau) ou Gmail mobile.
- HTML de plus de ~90 Ko : **Gmail tronque au-delà de 102 Ko** (« Message tronqué »), ce qui masquerait le lien de paiement ou le pied de page.
- Lien de paiement modifié ou cassé.

## Approches (choisies par Matthieu)

- **Logo — A. intégré au courriel** (image en pièce jointe inline, CID) — *choisi* : s'affiche même si les images externes sont bloquées ou si le site est inaccessible ; ~10 Ko par courriel. Écarté : B. lien vers une image du site (cadre vide tant que le lecteur n'autorise pas les images).
- **Construction — 2. outil dédié aux courriels** : `twig/inky-extra` (balisage Inky de Foundation for Emails → tableaux compatibles Outlook) + `twig/cssinliner-extra` (CSS converti en styles en ligne) — *choisi* : responsive mobile plus robuste. Écarté : 1. gabarit écrit à la main en tableaux (pas de dépendance, mais responsive à maintenir soi-même).

## Décisions

- Paquets : `twig/inky-extra`, `twig/cssinliner-extra` (et leurs dépendances `lorenzo/pinky`, `tijsverkoyen/css-to-inline-styles`) — installation vérifiée sans conflit en Symfony 8.2 / PHP 8.4.
- Gabarit commun dans `templates/emails/` (règle Twig du projet respectée : courriels et PDF uniquement), avec blocs pour le titre, le contenu, le bouton d'action, et des styles de marque dans un fichier CSS inliné.
- Logo : PNG existant `public/img/mriviere-wordmark-dark-*.png` (version claire), intégré via `email.image()` (espace de noms Twig vers `public/img`).
- **Aperçu réel avant généralisation** : le courriel « demande reçue » (FR) est refait en premier, déployé, et un **vrai courriel de test** est envoyé à `contact@rivierematthieu.com` ; les 12 autres ne passent au nouveau gabarit qu'après validation de Matthieu. Le site n'a pas encore de clients : déployer ce premier courriel directement est acceptable.
- Outil d'aperçu : une commande console qui envoie n'importe quel gabarit de courriel avec des **données d'exemple** à une adresse donnée (sert aussi aux retouches futures).
- Montants toujours via le filtre `cad` ; acompte via `Quote::getDepositCents()` (inchangé).

## Laissé au constructeur

- Source de la feuille CSS Foundation for Emails (licence MIT) : fichier versionné dans `templates/emails/`, allégé si nécessaire pour respecter la limite de taille.
- Balisage Inky exact, tailles du logo (2× pour les écrans haute densité), libellés et cible des boutons existants (lien de paiement, lien vers la fiche admin).
- Adaptation des tests (`MailerServiceTest` rend tous les gabarits : il faudra fournir la variable `email` et les filtres Inky/CSS) ; test de taille (< 90 Ko) sur chaque gabarit rendu.
- Nom et forme de la commande d'aperçu, jeu de données d'exemple.

# Changelog / Journal des modifications

## v0.2.4 — 2026-12-02

### Français

- Récupération des réponses à plusieurs publications associées au même article.
- Fusion chronologique et suppression des doublons.
- Indexation cumulative Mastodon et ATProto.
- Optimisation des performances et conservation des références historiques.
- Actualisation automatique sans cron ni base de données.
- Modération locale des commentaires Mastodon.
- Respect de la visibilité des publications.
- Conservation des protections OAuth et du fonctionnement sans cookie de session en lecture anonyme.
- Nouveaux tests de non-régression et documentation bilingue.

### English

- Retrieve replies from multiple posts associated with the same article.
- Merge replies chronologically and remove duplicates.
- Cumulative Mastodon and ATProto indexing.
- Improved performance and preservation of historical references.
- Automatic updates without cron or a database.
- Local moderation of Mastodon comments.
- Respect post visibility.
- Preserve OAuth protections and session-cookie-free anonymous reading.
- New regression tests and bilingual documentation.

## v0.2.3 — 2026-12-01

### Français

- Suppression du cookie de session Mastodon après déconnexion.
- Destruction de la session côté serveur.
- Conservation des protections contre les requêtes non autorisées.
- Ajout de 18 contrôles de non-régression.
- Validation fonctionnelle sur Souverain.ovh.
- Harmonisation des références à la licence ALF.

### English

- Remove the Mastodon session cookie after logout.
- Destroy the server-side session.
- Preserve protection against unauthorized requests.
- Add 18 regression checks.
- Functional validation on Souverain.ovh.
- Align project license references with the ALF license.

### Remerciements / Acknowledgements

Merci à [@FanchTheSystem@framapiaf.org](https://framapiaf.org/@FanchTheSystem) pour son signalement initial concernant les cookies de session, à l'origine des améliorations apportées dans les versions 0.2.2 et 0.2.3.

Special thanks to [@FanchTheSystem@framapiaf.org](https://framapiaf.org/@FanchTheSystem) for reporting the session cookie issue that led to the improvements in versions 0.2.2 and 0.2.3.

## v0.2.2 — 2026-12-01

### Français

- Aucun cookie de session Mastodon créé lors d'une consultation anonyme.
- Création de la session différée jusqu'à la demande d'authentification.
- Ajout de neuf contrôles HTTP de non-régression.
- Harmonisation des métadonnées NPM avec la licence ALF.

### English

- No Mastodon session cookie created during anonymous browsing.
- Session creation deferred until authentication is requested.
- Add nine HTTP regression checks.
- Align NPM metadata with the ALF license.

## v0.2.1

Première publication publique du module.

First public release of the module.

### Vulnérabilité connue

Le SDK officiel ATProto dépend actuellement de Zod 3.x,
concerné par l'avis de sécurité
[GHSA-mrhx-c7xc-m3w5](https://github.com/advisories/GHSA-mrhx-c7xc-m3w5).

Cette vulnérabilité présente un risque de déni de service
par épuisement de la mémoire. Son exploitabilité dans
Commentaires n'est pas établie.

Les dépendances actuelles sont conservées afin de préserver
la compatibilité du SDK et de l'authentification OAuth.
Une veille est assurée pour intégrer un correctif compatible
dès sa disponibilité.

### Known vulnerability

The official ATProto SDK currently depends on Zod 3.x,
affected by security advisory
[GHSA-mrhx-c7xc-m3w5](https://github.com/advisories/GHSA-mrhx-c7xc-m3w5).

This vulnerability presents a denial-of-service risk through
memory exhaustion. Its exploitability in Commentaires
has not been established.

Current dependencies are retained to preserve SDK and OAuth
authentication compatibility. Security updates are monitored
to integrate a compatible fix when available.

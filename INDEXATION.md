# Indexation et modération / Indexing and moderation

## Français

Créez un dossier privé **hors de toutes les racines web**, dédié à cette seule installation, avec des permissions `0700`. Par défaut : `_commentaires-index-private` au même niveau que la racine web (`www`, par exemple). Pour une autre arborescence ou plusieurs installations, indiquez le chemin absolu réel dans `index_directory` de `config.php`. Ne publiez jamais ce dossier par un alias ou un autre hôte web. Le compte exécutant PHP doit pouvoir y écrire.

L'index `index.json` et trois fichiers de verrouillage sont créés par PHP. Il contient les références des publications associées aux articles, les URL, dates et curseurs de pagination, pas les réponses ni les données de navigation. Un dossier par installation est obligatoire ; l'index contient une empreinte de la configuration pour détecter les réutilisations accidentelles. Ne copiez pas un index d'une autre installation. Si l'identité du compte change, ses anciennes références sont masquées : conservez une sauvegarde et reconstruisez l'index avec le compte voulu.

Les consultations déclenchent une exploration initiale progressive (au plus une reprise toutes les 30 secondes), puis des actualisations au plus toutes les 5 minutes et une revisite progressive de l'historique chaque semaine. Aucun cron nécessaire. Sans visite, pas d'actualisation. Les anciennes références ne sont pas supprimées en raison de leur âge. Les éditions observées sont prises en compte ; les références obsolètes peuvent rester dans l'index mais les publications sont revérifiées en direct avant affichage. Si l'API ne permet plus d'accéder à une ancienne discussion, l'index ne l'archive pas. Conservez une sauvegarde de l'index si les références historiques sont importantes.

Les publications originales publiques servent de points d'entrée et ne sont pas affichées comme commentaires. Le module fusionne leurs réponses, sans doublons ; les citations, boosts et republications ne sont pas importés comme réponses. Sur Mastodon, seuls les commentaires `public` sont affichés, pas `unlisted`, `private` ou `direct`. La publication depuis le site vise la publication racine valide la plus récente, une seule fois.

Les limites de sécurité (temps de traitement, nombre de fils et volume de réponses) et celles des API peuvent rendre un résultat partiel. L'indexation complète signifie que le parcours initial du fil accessible via l'API est terminé, non qu'une archive absolue de toutes les publications existe. Sans dossier privé par défaut, un parcours borné de secours reste possible ; un chemin explicitement configuré mais invalide doit être corrigé. Les erreurs sont signalées ; ne désactivez pas les protections HTTP.

### Modération Mastodon

Pour masquer des commentaires sur le site uniquement, créez `moderation.json` dans le dossier privé. Exemple fictif :

```json
{"mastodon":["https://example.social/@auteur/12345"]}
```

Les identifiants locaux, URI et URL exactes des réponses peuvent être utilisés. Retirez une entrée pour rétablir son affichage, si elle reste publique. Modifiez le JSON avec soin : une liste invalide bloque la lecture Mastodon afin de ne pas réexposer les commentaires masqués. Sauvegardez ce fichier séparément. La modération ATProto n'est pas implémentée dans cette version. Les changements ne bloquent personne sur le réseau et ne suppriment aucun message distant.

## English

Create a private directory **outside every web root**, dedicated to this installation, with `0700` permissions. By default, `_commentaires-index-private` is located alongside the document root (e.g. `www`). For another layout or multiple installations, set its real absolute path as `index_directory` in `config.php`. Never expose this directory through an alias or another virtual host. PHP must be able to write to it.

PHP creates `index.json` and three lock files. The index stores article-to-post references, URLs, dates and pagination cursors, not replies or visitor data. Use a separate directory per installation; a configuration fingerprint guards against accidental reuse. Do not copy an index from another installation. If an account identity changes, its old references are hidden: retain a backup and rebuild the index with the intended account.

Page visits trigger incremental initial backfill (at most once every 30 seconds), updates at most every five minutes and a progressive weekly historical rescan. No cron is needed; no visits means no updates. Old references are retained without age-based expiry. Observed edits are processed; stale references may remain but posts are checked live before display. If the API no longer exposes an old discussion, the index is not an archive of it. Back up the index if historical references matter.

Original public posts are entry points, not comments. Replies across matching roots are merged and deduplicated. Quotes, boosts and reposts are not imported as replies. Mastodon replies must be `public`, excluding `unlisted`, `private` and `direct`. Publishing from the site targets the newest valid root once.

Time, thread and response-size limits, as well as API limitations, can produce partial results. A complete initial index means the available API feed was traversed, not that every historic post is guaranteed available. If the default private directory is absent, bounded fallback search remains available; fix an explicitly configured invalid directory. Errors are reported; do not disable HTTP protections.

### Mastodon moderation

Create `moderation.json` in the private directory to hide individual comments locally. Fictional example:

```json
{"mastodon":["https://example.social/@author/12345"]}
```

Exact local IDs, URIs and URLs are accepted. Remove an entry to restore a still-public reply. Edit carefully: an invalid moderation list prevents Mastodon reading to avoid re-exposing hidden comments. Back up this file separately. ATProto moderation is not implemented in this release. This does not block users or delete remote posts.

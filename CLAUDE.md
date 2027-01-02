# CLAUDE.md

## Workflow Git

- **Commits** : faits exclusivement par l'utilisateur via GitHub Desktop. Ne jamais commiter, pousser ni fusionner soi-même. Une PR se crée (`gh pr create`) seulement à la demande de l'utilisateur, qui la relit et la fusionne : titre `vX.Y.Z` pour un plugin, description courte en français, sans mention d'IA ni donnée privée (nom de machine, adresse). En fin de tâche, lister les fichiers modifiés. Quand c'est utile pour garder des commits propres et séparés (par exemple avant d'enchaîner sur une autre tâche), signaler que c'est le bon moment pour committer, en précisant le périmètre du commit.

## Documentation utilisateur (repo voisin `../Documentation`)

- Changelog stable : `../Documentation/fr_FR/TVRemote/changelog.md` ; beta : `../Documentation/fr_FR/TVRemote/beta/changelog.md` ; doc : `../Documentation/fr_FR/TVRemote/index.md`.
- Format et ton : voir `../Documentation/CLAUDE.md`. Commits séparés de ceux de ce repo.
- Annonces sur le forum (structure, style, format des liens vers le changelog) : lire `../Documentation/_docs/forum-announcements.md` avant de rédiger.

## Compatibilité PHP

- Le code doit fonctionner en PHP 7.4 (Debian 11), 8.2 (Debian 12) et 8.4 (Debian 13). Debian 11 est en fin de vie : la compatibilité 7.4 est maintenue par choix, le temps que les utilisateurs migrent leur Jeedom vers Debian 12 minimum. Aucune syntaxe ni fonction propre à PHP 8.x.
- La CI (`checkPHPCompat.yml`, PR vers `beta`) analyse `core/`, `desktop/` et `plugin_info/` avec PHPStan niveau 0 en PHP 7.4, 8.2 et 8.4.
- Le poste de dev tourne en PHP 8.4 (dans WSL, Debian 13), la version la plus haute, pour faire apparaître les régressions et les `Deprecated` (installation : `../Documentation/_docs/dev-environment-wsl.md`).
- **Propriétés des classes du plugin qui étendent `eqLogic` ou `cmd`** : leur nom commence toujours par `_`, statiques comprises. Le Core (`DB::getFields`) prend toute autre propriété pour une colonne de la table `eqLogic` ou `cmd`, et la sauvegarde d'un équipement ou d'une commande échoue (« Unknown column … »). Les variables locales et les constantes ne sont pas concernées.

## Cycle de vie du démon

- Le démarrage, l'arrêt et le fichier PID suivent le modèle commun à tous les plugins (repo Documentation, `_docs/daemon-reference.md`) : port ouvert, Jeedom vérifié, fichier PID, puis `daemonStarted` ; `deamon_start()` appelle toujours `deamon_stop()` ; un port pris par un autre programme est signalé (`portConflict()`), jamais libéré de force.
- Tests : `tests/test_daemonLifecycle.py` et `tests/php/check_daemon_lifecycle.php` (vrai démon, faux Jeedom, aucune TV contactée).

## Tests

- Tests du démon et du PHP sans Jeedom : dans WSL (Debian 13, Python 3.12.16 par pyenv, PHP 8.4), comme sur une box ; mise en place : `../Documentation/_docs/dev-environment-wsl.md`. Depuis PowerShell, dans `resources/tvremoted` (WSL reprend le dossier courant) : `wsl -d Debian -- '$HOME/venvs/tvremote/bin/python' -m unittest discover -s tests -t .` (guillemets simples : `$HOME` est remplacé par bash, pas par PowerShell).
- Le `.venv` Windows sert à VS Code (Pylance) ; le PHP Windows n'est pas utilisé.

## JavaScript

- Écouteurs posés sur un élément qui survit à la navigation (`document`, `document.body`, `window`, une fenêtre `jeeDialog`) : mécanisme du Core, avec une fonction nommée préfixée par l'identifiant du plugin, `document.body.unRegisterEvent('click', 'tvremotePageClick').registerEvent('click', function tvremotePageClick(event) { … })`. Le Core les retire au changement de page, et le retrait par nom évite les doublons quand le script est réexécuté. Jamais de garde `window._…Attached`, ni de fonction rangée sur `window`. Pont jQuery : espace de noms, `$('body').off('evt.tvremoteBridge').on('evt.tvremoteBridge', …)`.

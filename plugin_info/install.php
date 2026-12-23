<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';

/**
 * Accès à l'API du plugin limité au serveur local (mode de l'API dans la configuration de Jeedom) : seul le démon
 * l'utilise, par 127.0.0.1. Réappliqué à chaque mise à jour, journalisé quand il change.
 */
function tvremote_restrictApiToLocalhost() {
    $apiMode = config::byKey('api::tvremote::mode');
    if ($apiMode != 'localhost') {
        config::save('api::tvremote::mode', 'localhost');
        log::add('tvremote', 'info', '[API] Accès à l\'API du plugin limité au serveur local (était : ' . ($apiMode == '' ? 'enable' : $apiMode) . ')');
    }
}

/**
 * Ménage dans les répertoires du plugin : fichiers d'anciennes versions, que la mise à jour du Core ne supprime pas.
 *
 * Appelée par le Core après chaque installation ou mise à jour du plugin, même désactivé, avant tvremote_install ou
 * tvremote_update. N'utilise pas la classe tvremote : le Core ne la charge pas quand le plugin est désactivé.
 */
function tvremote_post_plugin_install(): void {
    $pluginDir = dirname(__DIR__);
    try {
        $pathsToRemove = array(
            // Accepte fichiers ET répertoires (rm -rf) — ajouter ici les chemins à supprimer à chaque mise à jour
            $pluginDir . '/core/php/.htaccess',
            // Fichiers de développement livrés par d'anciennes versions (exclus de l'archive)
            $pluginDir . '/.github',
            $pluginDir . '/.vscode',
            $pluginDir . '/tests',
            $pluginDir . '/.gitattributes',
            $pluginDir . '/.gitignore',
            $pluginDir . '/CLAUDE.md',
            $pluginDir . '/README.md',
            $pluginDir . '/phpstan.neon.dist',
            $pluginDir . '/.flake8',
            $pluginDir . '/ruff.toml',
            $pluginDir . '/resources/tvremoted/tests',
        );
        $cleanupRemoved = 0;
        $cleanupErrors = 0;
        foreach ($pathsToRemove as $path) {
            if (file_exists($path)) {
                $output = array();
                $returnVar = 0;
                exec('rm -rf ' . escapeshellarg($path) . ' 2>&1', $output, $returnVar);
                if ($returnVar !== 0) {
                    $cleanupErrors++;
                    log::add('tvremote', 'warning', '[CLEANUP_KO] Echec suppression "' . $path . '" (Code: ' . $returnVar . ') : ' . implode(' ', $output));
                } else {
                    $cleanupRemoved++;
                    log::add('tvremote', 'info', '[CLEANUP_OK] Chemin supprimé : ' . $path);
                }
            }
        }
        $cleanupSummary = count($pathsToRemove) . ' chemin(s) vérifié(s), ' . $cleanupRemoved . ' supprimé(s)';
        if ($cleanupErrors > 0) {
            $cleanupSummary .= ', ' . $cleanupErrors . ' erreur(s)';
        }
        log::add('tvremote', 'debug', '[CLEANUP] ' . $cleanupSummary);
    } catch (Exception $e) {
        log::add('tvremote', 'warning', '[CLEANUP_KO] Erreur lors du nettoyage : ' . $e->getMessage());
    }
}

// Fonction exécutée automatiquement après l'installation du plugin
function tvremote_install() {
    $pluginVersion = tvremote::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'tvremote');

    message::removeAll('tvremote', 'install');
    message::add('tvremote', sprintf(__('Activation du plugin TV Remote (version %s)', __FILE__), $pluginVersion), '', 'install');

    tvremote::getPythonDepFromRequirements();
    tvremote_restrictApiToLocalhost();

    if (config::byKey('pythonVersion', 'tvremote') == '') {
        config::save('pythonVersion', '?.?.?', 'tvremote');
    }
    if (config::byKey('pyenvVersion', 'tvremote') == '') {
        config::save('pyenvVersion', '?.?.?', 'tvremote');
    }
    if (config::byKey('socketport', 'tvremote') == '') {
        config::save('socketport', tvremote::SOCKET_PORT, 'tvremote');
    }
    if (config::byKey('cyclefactor', 'tvremote') == '') {
        config::save('cyclefactor', '1.0', 'tvremote');
    }
    if (config::byKey('tvLogLevel', 'tvremote') == '') {
        config::save('tvLogLevel', 'daemon', 'tvremote');
    }
    if (config::byKey('debugInstallUpdates', 'tvremote') == '') {
        config::save('debugInstallUpdates', '0', 'tvremote');
    }
    if (config::byKey('debugRestorePyEnv', 'tvremote') == '') {
        config::save('debugRestorePyEnv', '0', 'tvremote');
    }
    if (config::byKey('debugRestoreVenv', 'tvremote') == '') {
        config::save('debugRestoreVenv', '0', 'tvremote');
    }
    if (config::byKey('disableUpdateMsg', 'tvremote') == '') {
        config::save('disableUpdateMsg', '0', 'tvremote');
    }
    if (config::byKey('logFiltersEnabled', 'tvremote') == '') {
        config::save('logFiltersEnabled', '0', 'tvremote');
    }

    tvremote::createLogFiltersFile();

    $dependencyInfo = tvremote::dependancy_info();
    if (!isset($dependencyInfo['state'])) {
        message::add('tvremote', __('Veuillez vérifier les dépendances', __FILE__));
    } elseif ($dependencyInfo['state'] === 'nok') {
        try {
            $plugin = plugin::byId('tvremote');
            $plugin->dependancy_install();
        } catch (\Throwable $th) {
            message::add('tvremote', __('Une erreur est survenue à la mise à jour automatique des dépendances. Vérifiez les logs et relancez les dépendances manuellement', __FILE__));
        }
    }
}

// Fonction exécutée automatiquement après la mise à jour du plugin
function tvremote_update() {
    $pluginVersion = tvremote::getPluginVersion();
    config::save('pluginVersion', $pluginVersion, 'tvremote');

    if (config::byKey('disableUpdateMsg', 'tvremote', '0') === '0') {
        message::removeAll('tvremote', 'update');
        message::add('tvremote', sprintf(__('Mise à jour du plugin TV Remote (version %s)', __FILE__), $pluginVersion), '', 'update');
    }

    tvremote::getPythonDepFromRequirements();
    tvremote_restrictApiToLocalhost();

    if (config::byKey('pythonVersion', 'tvremote') == '') {
        config::save('pythonVersion', '?.?.?', 'tvremote');
    }
    if (config::byKey('pyenvVersion', 'tvremote') == '') {
        config::save('pyenvVersion', '?.?.?', 'tvremote');
    }
    if (config::byKey('socketport', 'tvremote') == '') {
        config::save('socketport', tvremote::SOCKET_PORT, 'tvremote');
    }
    if (config::byKey('cyclefactor', 'tvremote') == '') {
        config::save('cyclefactor', '1.0', 'tvremote');
    }
    if (config::byKey('tvLogLevel', 'tvremote') == '') {
        config::save('tvLogLevel', 'daemon', 'tvremote');
    }
    if (config::byKey('debugInstallUpdates', 'tvremote') == '') {
        config::save('debugInstallUpdates', '0', 'tvremote');
    }
    if (config::byKey('debugRestorePyEnv', 'tvremote') == '') {
        config::save('debugRestorePyEnv', '0', 'tvremote');
    }
    if (config::byKey('debugRestoreVenv', 'tvremote') == '') {
        config::save('debugRestoreVenv', '0', 'tvremote');
    }
    if (config::byKey('disableUpdateMsg', 'tvremote') == '') {
        config::save('disableUpdateMsg', '0', 'tvremote');
    }
    if (config::byKey('logFiltersEnabled', 'tvremote') == '') {
        config::save('logFiltersEnabled', '0', 'tvremote');
    }

    tvremote::createLogFiltersFile();

    $dependencyInfo = tvremote::dependancy_info();
    if (!isset($dependencyInfo['state'])) {
        message::add('tvremote', __('Veuillez vérifier les dépendances', __FILE__));
    } elseif ($dependencyInfo['state'] === 'nok') {
        try {
            $plugin = plugin::byId('tvremote');
            $plugin->dependancy_install();
        } catch (\Throwable $th) {
            message::add('tvremote', __('Une erreur est survenue à la mise à jour automatique des dépendances. Vérifiez les logs et relancez les dépendances manuellement', __FILE__));
        }
    }

    // Migration v1.3.17 : initialisation de enable_ime pour les équipements existants
    foreach (eqLogic::byType('tvremote') as $_eqLogic) {
        if ($_eqLogic->getConfiguration('enable_ime', '') === '') {
            $_eqLogic->setConfiguration('enable_ime', 1);
            $_eqLogic->save();
        }
    }

}

// Fonction exécutée automatiquement après la suppression du plugin
function tvremote_remove() {

}

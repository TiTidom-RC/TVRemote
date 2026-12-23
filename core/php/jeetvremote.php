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

try {
    require_once dirname(__FILE__) . "/../../../../core/php/core.inc.php";

    if (!jeedom::apiAccess(init('apikey'), 'tvremote')) {
        http_response_code(403); // refus vu par le démon, qui vérifie sa clé avant de s'annoncer démarré
        echo __('Vous n\'etes pas autorisé à effectuer cette action', __FILE__);
        die();
    }
    if (init('test') !== '') {
        echo 'OK';
        die();
    }
    $result = json_decode(file_get_contents("php://input"), true);

    // Gestion des erreurs JSON (important pour PHP 8.4+)
    if (json_last_error() !== JSON_ERROR_NONE) {
        log::add('tvremote', 'error', '[CALLBACK] JSON decode error: ' . json_last_error_msg());
        die();
    }

    if (!is_array($result)) {
        log::add('tvremote', 'error', '[CALLBACK] Result is not an array');
        die();
    }

    // Traitement dans la classe (testable sans Jeedom)
    tvremote::onDaemonMessage($result);
} catch (\Throwable $e) {
    log::add('tvremote', 'error', '[CALLBACK] Exception :: ' . tvremote::maskSecrets($e->getMessage()));
}

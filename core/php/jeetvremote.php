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

    header('Content-Type: application/json');
    if (!tvremote::checkCallbackApiKey()) {
        log::add('tvremote', 'warning', '[CALLBACK] Access denied (API key or address not allowed)');
        http_response_code(403); // sans lui, PHP répond 200 et le démon croit sa clé acceptée
        echo json_encode(['status' => 'error', 'message' => 'Access denied']);
        exit;
    }
    // Message redirigé (de HTTP vers HTTPS, par exemple) : il arrive en GET, sans son contenu
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        log::add('tvremote', 'warning', '[CALLBACK] POST expected (HTTP redirection?)');
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }
    $body = file_get_contents('php://input');
    $result = json_decode($body, true);
    if (!is_array($result)) {
        log::add('tvremote', 'error', '[CALLBACK] Invalid JSON (' . json_last_error_msg() . ', ' . strlen($body) . ' bytes)');
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid JSON']);
        exit;
    }
    // Vérification faite par le démon à son démarrage
    if (isset($result['test'])) {
        echo json_encode(['status' => 'ok']);
        exit;
    }

    // Traitement dans la classe (testable sans Jeedom)
    tvremote::onDaemonMessage($result);
} catch (\Throwable $e) {
    log::add('tvremote', 'error', '[CALLBACK] Exception :: ' . tvremote::maskSecrets($e->getMessage()));
}

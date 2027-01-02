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

/* * ***************************Includes********************************* */
require_once __DIR__  . '/../../../../core/php/core.inc.php';

class tvremote extends eqLogic {
    /* ************************** Variables Globales ****************************** */

    const PYTHON3_PATH = __DIR__ . '/../../resources/venv/bin/python3';
    const PYENV_PATH = '/opt/pyenv/bin/pyenv';
    /** Port du démon par défaut (ordres de Jeedom) */
    const SOCKET_PORT = '61112';
    /** Limite d'attente du démarrage du démon, en secondes */
    private const DAEMON_START_TIMEOUT = 20;

    /*
     * Permet de définir les possibilités de personnalisation du widget (en cas d'utilisation de la fonction 'toHtml' par exemple)
     * Tableau multidimensionnel - exemple: array('custom' => true, 'custom::layout' => false) */
    public static $_widgetPossibility = array('custom' => true);

    /*
     * Permet de crypter/décrypter automatiquement des champs de configuration du plugin
     * Exemple : "param1" & "param2" seront cryptés mais pas "param3"
     */
    // public static $_encryptConfigKey = array('voiceRSSAPIKey');

    /* ************************ Méthodes statiques : Démon & Dépendances *************************** */

    public static function backupExclude() {
        return [
            'resources/venv'
        ];
    }

    public static function dependancy_install() {
        log::remove(__CLASS__ . '_update');

        // debug options for install script
        $script_sysUpdates = 0;
        $script_restorePyEnv = 0;
        $script_restoreVenv = 0;

        if (config::byKey('debugInstallUpdates', 'tvremote') === '1') {
            $script_sysUpdates = 1;
            config::save('debugInstallUpdates', '0', 'tvremote');
        }
        if (config::byKey('debugRestorePyEnv', 'tvremote') === '1') {
            $script_restorePyEnv = 1;
            config::save('debugRestorePyEnv', '0', 'tvremote');
        }
        if (config::byKey('debugRestoreVenv', 'tvremote') === '1') {
            $script_restoreVenv = 1;
            config::save('debugRestoreVenv', '0', 'tvremote');
        }

        return array('script' => __DIR__ . '/../../resources/install_#stype#.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependency' . ' ' . $script_sysUpdates . ' ' . $script_restorePyEnv . ' ' . $script_restoreVenv, 'log' => log::getPathToLog(__CLASS__ . '_update'));
    }

    public static function dependancy_info() {
        $return = array();
        $return['log'] = log::getPathToLog(__CLASS__ . '_update');
        $return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependency';

        if (file_exists(jeedom::getTmpFolder(__CLASS__) . '/dependency')) {
            $return['state'] = 'in_progress';
        } else {
            if (exec(system::getCmdSudo() . system::get('cmd_check') . '-Ec "python3\-requests|python3\-setuptools|python3\-dev|python3\-venv"') < 4) {
                $return['state'] = 'nok';
                log::add(__CLASS__, 'debug', '[Python-Dep] System packages missing (python3-requests, python3-setuptools, python3-dev, or python3-venv)');
            } elseif (!file_exists(self::PYTHON3_PATH)) {
                $return['state'] = 'nok';
                log::add(__CLASS__, 'debug', '[Python-Dep] Python venv executable not found at: ' . self::PYTHON3_PATH);
            } else {
                $expectedCount = config::byKey('pythonDepNum', 'tvremote', 0, true);
                $pythonDepString = config::byKey('pythonDepString', 'tvremote', '', true);

                $cmd = self::PYTHON3_PATH . ' -m pip --no-cache-dir freeze | grep -Ewci "' . $pythonDepString . '"';
                $foundCount = exec($cmd);

                if ($foundCount < $expectedCount) {
                    $return['state'] = 'nok';
                    log::add(__CLASS__, 'debug', '[Python-Dep] Missing Dependencies. Found: ' . $foundCount . ' / Expected: ' . $expectedCount);
                    log::add(__CLASS__, 'debug', '[Python-Dep] Regex used: ' . $pythonDepString);
                    // Log actual pip freeze content for debugging
                    $pipFreeze = shell_exec(self::PYTHON3_PATH . ' -m pip --no-cache-dir freeze');
                    log::add(__CLASS__, 'debug', '[Python-Dep] Pip Freeze Output: ' . str_replace(PHP_EOL, ' | ', trim($pipFreeze)));
                } else {
                    $return['state'] = 'ok';
                    log::add(__CLASS__, 'debug', '[Python-Dep] Dependencies installed. State : OK');
                }
            }
        }
        return $return;
    }

    private static function daemonPidFile(): string {
        return jeedom::getTmpFolder(__CLASS__) . '/deamon.pid'; // ne PAS modifier
    }

    /**
     * Numéro du démon démarré (son fichier PID est écrit une fois le démarrage réussi), 0 s'il ne tourne pas.
     */
    private static function daemonPid(): int {
        $pid = (int)@file_get_contents(self::daemonPidFile());
        return $pid > 0 && @posix_getsid($pid) !== false ? $pid : 0;
    }

    /**
     * Clé API du plugin envoyée par le démon dans l'en-tête X-Api-Key.
     */
    public static function checkCallbackApiKey(): bool {
        return jeedom::apiAccess($_SERVER['HTTP_X_API_KEY'] ?? '', __CLASS__);
    }

    /**
     * Lit l'état du démon, sans rien modifier.
     */
    public static function deamon_info() {
        return ['log' => __CLASS__, 'state' => self::daemonPid() > 0 ? 'ok' : 'nok', 'launchable' => 'ok'];
    }

    public static function deamon_start() {
        // Toujours, même si le démon est vu arrêté : un démon sans fichier PID garderait le port, et aucun autre ne pourrait démarrer
        self::deamon_stop();

        try {
            self::getPyEnvVersion();
            self::getPythonVersion();
        } catch (Exception $e) {
            log::add('tvremote', 'error', '[DAEMON][START][PyVersions] Exception :: ' . self::maskSecrets($e->getMessage()));
        }

        $cmd = self::daemonCommand();
        log::add(__CLASS__, 'debug', 'Daemon Cmd :: ' . self::maskSecrets($cmd));
        log::add(__CLASS__, 'info', 'Lancement du démon');
        $launched = (int)exec($cmd . ' & echo $!');
        $deadline = microtime(true) + self::DAEMON_START_TIMEOUT;
        while (self::daemonPid() === 0) {
            // Démon déjà terminé : échec, ou port pris par un autre lancé au même moment, qui finit de démarrer
            if (@posix_getsid($launched) === false) {
                $deadline = min($deadline, microtime(true) + 5);
            }
            if (microtime(true) >= $deadline) {
                $conflict = self::portConflict();
                log::add(__CLASS__, 'error', $conflict ?? __('Impossible de lancer le démon, vérifiez le log', __FILE__),
                    $conflict === null ? 'unableStartDeamon' : 'unableStartDeamon::port');
                return false;
            }
            usleep(200000);
        }
        message::removeAll(__CLASS__, 'unableStartDeamon', true);
        config::save('scanState', '0', 'tvremote');
        return true;
    }

    /**
     * Port du démon déjà pris par un autre plugin ou un autre programme : message qui donne son nom, jamais sa ligne de commande, qui peut
     * contenir un secret. null si le port n'est pas en cause.
     */
    private static function portConflict(): ?string {
        $port = (int)config::byKey('socketport', __CLASS__, self::SOCKET_PORT);
        // Même ouverture que celle du démon
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($socket === false) {
            return null;
        }
        socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
        $inUse = !@socket_bind($socket, '127.0.0.1', $port) && socket_last_error($socket) === SOCKET_EADDRINUSE;
        socket_close($socket);
        if (!$inUse) {
            return null;
        }
        // Seuls les numéros des processus sont écrits sur la sortie, le premier suffit
        $pid = (int)exec(system::getCmdSudo() . 'fuser ' . $port . '/tcp 2>/dev/null');
        if (preg_match('~/plugins/([\w-]+)/~', (string)@file_get_contents('/proc/' . $pid . '/cmdline'), $match) === 1) {
            if ($match[1] === __CLASS__) {
                return null; // démon lancé au même moment, encore en cours de démarrage
            }
            return sprintf(__("Le port %s est déjà utilisé par le plugin « %s » : changez le port de l'un des deux plugins", __FILE__), $port, $match[1]);
        }
        $program = trim((string)@file_get_contents('/proc/' . $pid . '/comm'));
        if ($program !== '') {
            return sprintf(__("Le port %s est déjà utilisé par le programme « %s » : changez le port de l'un des deux", __FILE__), $port, $program);
        }
        return sprintf(__("Le port %s est déjà utilisé par un autre programme : changez le port de l'un des deux", __FILE__), $port);
    }

    /**
     * Commande de lancement du démon, sa sortie écrite dans son log. Contient la clé API : jamais journalisée sans maskSecrets().
     */
    private static function daemonCommand(): string {
        $path = realpath(__DIR__ . '/../../resources/tvremoted');
        $cmd = self::PYTHON3_PATH . " {$path}/tvremoted.py";
        $cmd .= ' --loglevel ' . log::convertLogLevel(log::getLogLevel(__CLASS__));
        $cmd .= ' --tvloglevel ' . config::byKey('tvLogLevel', __CLASS__, 'daemon');
        $cmd .= ' --logfiltersenabled ' . (config::byKey('logFiltersEnabled', __CLASS__, '0') ? '1' : '0');
        $cmd .= ' --pluginversion ' . config::byKey('pluginVersion', __CLASS__, '0.0.0');
        $cmd .= ' --socketport ' . config::byKey('socketport', __CLASS__, self::SOCKET_PORT);
        $cmd .= ' --cyclefactor ' . config::byKey('cyclefactor', __CLASS__, '1.0');
        $cmd .= ' --jeedomname ' . preg_replace('/\s+/', '', config::byKey('name', 'core', 'Jeedom'));
        $cmd .= ' --callback ' . network::getNetworkAccess('internal', 'http:127.0.0.1:port:comp') . '/plugins/tvremote/core/php/jeetvremote.php'; // chemin du callback
        $cmd .= ' --apikey ' . jeedom::getApiKey(__CLASS__);
        $cmd .= ' --pid ' . self::daemonPidFile();
        return $cmd . ' >> ' . log::getPathToLog('tvremote_daemon') . ' 2>&1';
    }

    public static function deamon_stop() {
        $pid = self::daemonPid();
        if ($pid > 0) {
            system::kill($pid, false); // SIGTERM seul, sans SIGKILL immédiat : le démon s'arrête proprement
            for ($i = 0; $i < 30 && @posix_getsid($pid) !== false; $i++) {
                usleep(100000); // Attend max 3s que le processus meure
            }
        }
        @unlink(self::daemonPidFile());
        system::kill('tvremoted.py'); // Démon bloqué, en cours de démarrage ou sans fichier PID
    }

    /**
     * Texte avec les secrets masqués (clé API, tokens, mots de passe, identifiants d'URL), avant log::add de tout contenu reçu ou envoyé.
     * Mêmes règles, dans le même ordre, que maskSecrets côté démon (resources/tvremoted/jeedom/utils.py).
     */
    public static function maskSecrets($_text) {
        static $patterns = null;
        if ($patterns === null) {
            // Noms secrets, seuls ou en fin de nom composé : password, mqtt_password, accessToken, mqttPass…
            $names = '\w*(?:(?:api|private|secret|access)[_-]?key|token|secret|password|passwd|passphrase|pwd|code_?verifier)|(?:\w*(?:_|(?-i:[a-z](?=P))))?pass';
            $name = '\b(?:' . $names . ')';
            // Les plus courants, noms entiers : pour les écritures avec espaces (« password : abc »), où rien ne distingue un mot de passe d'une phrase
            $commonName = '(?<!\[)\b(?:(?:access_?|refresh_?|mcp_?)?token|api[_-]?key|client_?secret|code_?verifier|password|passwd|passphrase|pass|pwd)';
            $notSecret = '(?!(?:null|true|false|none)(?:[\s&,;)\]}"\'\\\\]|$))';
            // Valeur sans guillemets, jusqu'à un séparateur ou un guillemet échappé ou non ; une suite de \ est lue d'un bloc (temps linéaire)
            $value = '(?:[^\s&,}\\\\"\']|\\\\+(?![\\\\"\']))++';
            // Début d'une URL, ancré en début de mot : sans cela, temps quadratique sur un long texte à points
            $scheme = '(?<![a-z0-9+.-])[a-z][a-z0-9+.-]*:(?:\\\\?/){2}';
            $patterns = [
                // Identifiants dans une URL, y compris échappée en JSON : l'URL reste lisible (avant la règle des noms, « token:… » pouvant être un identifiant)
                '~(' . $scheme . ')[^\s/?#"\'@:\\\\]+:[^\s/?#"\']*@~i',
                '~(' . $scheme . ')[^\s/?#"\':\\\\]+@~i',
                '/(\bbearer\s+)' . $value . '/i',
                // Argument de la ligne de commande du démon
                '/(--apikey\s+\\\\*["\']?)' . $value . '/',
                // Un nom secret et sa valeur, selon la forme écrite. Chaîne : "password":"abc", 'password' => 'abc', {'password': 'abc'}, ou \"password\":\"abc\" dans un JSON
                // contenu dans un autre. \2 : échappement du guillemet ouvrant ; un \ ou un guillemet de la valeur s'écrit alors \2\2\ suivi de ce
                // caractère. Lue jusqu'au guillemet fermant, ou jusqu'à la fin d'un texte coupé
                '/(' . $name . '#?\\\\*["\']?\s*(?::|=>?)\s*(\\\\*)(["\']))(?=\S)(?:\2\2\\\\[\\\\"\']|(?!\2\3).)++/is',
                // Nombre : "token":123, remplacé par une chaîne ; ni 0 ni 1 (oui ou non), ni une quantité ("maxToken":4096)
                '/(\b(?!(?:max|min|nb)(?-i:[_A-Z]))(?:' . $names . ')#?(\\\\*["\'])\s*:\s*)' . $notSecret . '(?![01](?![\w.+-]))[\w.+-]+/i',
                // Valeur collée, sans guillemets : pwd=abc, token: abc
                '/(' . $name . '(?:=|:\s+))' . $notSecret . $value . '/i',
                // Autres écritures sans guillemets : password:abc, password : abc, password = abc ; ni « a::token::b », ni « == », ni du code ($x)
                '/(' . $commonName . '(?:\s*:(?!:)\s*|\s*=(?![=>])\s*))(?!\$)' . $notSecret . $value . '/i',
            ];
        }
        return preg_replace(
            $patterns,
            ['$1uSeR:sEcReT@', '$1uSeR@', '$1sEcReT', '$1sEcReT', '$1sEcReT', '$1$2sEcReT$2', '$1sEcReT', '$1sEcReT'],
            (string) $_text
        ) ?? '[contenu masqué : filtrage impossible]';
    }

    public static function sendToDaemon($params) {
        try {
            $deamon_info = self::deamon_info();
            if ($deamon_info['state'] !== 'ok') {
                event::add('jeedom::alert', array(
                    'level' => 'danger',
                    'page' => 'tvremote',
                    'message' => __('[KO] Communication impossible avec le démon car il n\'est pas démarré !', __FILE__),
                ));
                throw new Exception("Communication impossible avec le démon car il n'est pas démarré !");
            }
            $params['apikey'] = jeedom::getApiKey(__CLASS__);
            $payLoad = json_encode($params);
            $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            if ($socket === false) {
                throw new Exception('socket_create :: ' . socket_strerror(socket_last_error()));
            }
            // socket_connect renvoie false sans lever d'exception (port fermé : démon en cours de démarrage ou d'arrêt)
            if (!@socket_connect($socket, '127.0.0.1', config::byKey('socketport', __CLASS__, self::SOCKET_PORT))) {
                $error = socket_strerror(socket_last_error($socket));
                socket_close($socket);
                throw new Exception('socket_connect :: ' . $error);
            }
            socket_write($socket, $payLoad, strlen($payLoad));
            socket_close($socket);
        } catch (\Throwable $e) {
            log::add('tvremote', 'error', '[SOCKET][SendToDaemon] Exception :: ' . self::maskSecrets($e->getMessage()));
            return false;
        }
    }

    /* ************************ Static Methods : PLUGIN *************************** */

    public static function getPluginVersion() {
        $pluginVersion = '0.0.0';
        try {
            if (!file_exists(dirname(__FILE__) . '/../../plugin_info/info.json')) {
                log::add('tvremote', 'warning', '[Plugin-Version] fichier info.json manquant');
                return $pluginVersion;
            }
            $data = json_decode(file_get_contents(dirname(__FILE__) . '/../../plugin_info/info.json'), true);
            if (!is_array($data)) {
                log::add('tvremote', 'warning', '[Plugin-Version] Impossible de décoder le fichier info.json');
                return $pluginVersion;
            }
            try {
                $pluginVersion = $data['pluginVersion'];
                // $pluginVersion .= " (" . update::byLogicalId('tvremote')->getLocalVersion() . ")";
            } catch (\Exception $e) {
                log::add('tvremote', 'warning', '[Plugin-Version] Impossible de récupérer la version du plugin');
            }
        } catch (\Exception $e) {
            log::add('tvremote', 'debug', '[Plugin-Version] Get ERROR :: ' . self::maskSecrets($e->getMessage()));
        }
        log::add('tvremote', 'info', '[Plugin-Version] PluginVersion :: ' . $pluginVersion);
        return $pluginVersion;
    }

    public static function getPythonDepFromRequirements() {
        $pythonDepString = '';
        $pythonDepNum = 0;
        try {
            if (!file_exists(dirname(__FILE__) . '/../../resources/requirements.txt')) {
                log::add('tvremote', 'error', '[Python-Dep] Fichier requirements.txt manquant');
                config::save('pythonDepString', $pythonDepString, 'tvremote');
                config::save('pythonDepNum', $pythonDepNum, 'tvremote');
                return false;
            }
            $data = file_get_contents(dirname(__FILE__) . '/../../resources/requirements.txt');
            if (!is_string($data)) {
                log::add('tvremote', 'error', '[Python-Dep] Impossible de lire le fichier requirements.txt');
                config::save('pythonDepString', $pythonDepString, 'tvremote');
                config::save('pythonDepNum', $pythonDepNum, 'tvremote');
                return false;
            }
            $lines = explode("\n", $data);
            $packages = array();
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, '#') === 0) {
                    continue; // Ignore les lignes vides et les commentaires
                }
                // Retire les extras [async], [dev], etc.
                $line = preg_replace('/\[[^\]]*\]/', '', $line);
                // Normalise le nom du package pour regex : remplace - ou _ par [-_] (pour supporter les incohérences pip)
                // Exemple: adb-shell==0.4.4 devient adb[-_]shell==0.4.4
                if (preg_match('/^([a-zA-Z0-9_-]+)(.*)$/', $line, $matches)) {
                    $packageName = preg_replace('/[-_]/', '[-_]', $matches[1]);
                    $versionPart = $matches[2]; // ==0.4.4, >=1.0, etc.
                    $packages[] = $packageName . $versionPart;
                }
            }
            $packages = array_unique($packages);
            $pythonDepString = join("|", $packages);
            $pythonDepNum = count($packages);

            if (config::byKey('pythonDepString', 'tvremote') != $pythonDepString) {
                config::save('pythonDepString', $pythonDepString, 'tvremote');
            }
            if (config::byKey('pythonDepNum', 'tvremote') != $pythonDepNum) {
                config::save('pythonDepNum', $pythonDepNum, 'tvremote');
            }
        } catch (\Exception $e) {
            log::add('tvremote', 'debug', '[Python-Dep] Get requirements.txt ERROR :: ' . self::maskSecrets($e->getMessage()));
            return false;
        }
        log::add('tvremote', 'debug', '[Python-Dep] Validated dependencies regex : ' . $pythonDepString . " / Expected packages count : " . $pythonDepNum);

        return true;
    }

    public static function getPythonVersion() {
        $pythonVersion = '0.0.0';
        try {
            if (file_exists(self::PYTHON3_PATH)) {
                $pythonVersion = exec(system::getCmdSudo() . self::PYTHON3_PATH . " --version | awk '{ print $2 }'");
                config::save('pythonVersion', $pythonVersion, 'tvremote');
            } else {
                log::add('tvremote', 'error', '[Python-Version] Python File :: KO');
            }
        } catch (\Exception $e) {
            log::add('tvremote', 'error', '[Python-Version] Exception :: ' . self::maskSecrets($e->getMessage()));
        }
        log::add('tvremote', 'info', '[Python-Version] PythonVersion :: ' . $pythonVersion);
        return $pythonVersion;
    }

    public static function getPyEnvVersion() {
        $pyenvVersion = '0.0.0';
        try {
            if (file_exists(self::PYENV_PATH)) {
                $pyenvVersion = exec(system::getCmdSudo() . self::PYENV_PATH . " --version | awk '{ print $2 }'");
                config::save('pyenvVersion', $pyenvVersion, 'tvremote');
            } elseif (file_exists(self::PYTHON3_PATH)) {
                $pythonPyEnvInUse = (exec(system::getCmdSudo() . 'dirname $(readlink ' . self::PYTHON3_PATH . ') | grep -Ewc "opt/pyenv"') == 1) ? true : false;
                if (!$pythonPyEnvInUse) {
                    $pyenvVersion = "-";
                    config::save('pyenvVersion', $pyenvVersion, 'tvremote');
                }
            } else {
                log::add('tvremote', 'error', '[PyEnv-Version] PyEnv File :: KO');
            }
        } catch (\Exception $e) {
            log::add('tvremote', 'error', '[PyEnv-Version] Exception :: ' . self::maskSecrets($e->getMessage()));
        }
        log::add('tvremote', 'info', '[PyEnv-Version] PyEnvVersion :: ' . $pyenvVersion);
        return $pyenvVersion;
    }

    public static function changeScanState($_scanState) {
        log::add('tvremote', 'debug', '[changeScanState] Received state: ' . $_scanState);
        if ($_scanState === "scanOn") {
            $value = array('cmd' => 'scanOn');
            self::sendToDaemon($value);
        } else {
            $value = array('cmd' => 'scanOff');
            self::sendToDaemon($value);
        }
    }

    public static function sendBeginPairing($_mac = null, $_host = null, $_port = null) {
        if (!is_null($_mac)) {
            $value = array(
                'cmd' => 'sendBeginPairing',
                'mac' => $_mac,
                'host' => $_host,
                'port' => $_port
            );
            self::sendToDaemon($value);
            return 'OK';
        } else {
            log::add('tvremote', 'debug', '[sendBeginPairing] MAC is missing :: KO');
            return 'MAC is missing (KO)';
        }
    }

    public static function sendPairCode($_mac = null, $_host = null, $_port = null, $_paircode = null) {
        if (!is_null($_mac)) {
            $value = array(
                'cmd' => 'sendPairCode',
                'mac' => $_mac,
                'host' => $_host,
                'port' => $_port,
                'paircode' => $_paircode
            );
            self::sendToDaemon($value);
            return 'OK';
        } else {
            log::add('tvremote', 'debug', '[sendPairCode] MAC is missing :: KO');
            return 'MAC is missing (KO)';
        }
    }

    public static function sendBeginPairingAdb($_mac = null, $_host = null) {
        if (is_null($_mac)) {
            log::add('tvremote', 'debug', '[sendBeginPairingAdb] MAC is missing :: KO');
            throw new Exception(__('MAC manquante', __FILE__));
        }

        // Verify ADB prerequisites
        $eqLogic = tvremote::byLogicalId($_mac, 'tvremote');
        if (!is_object($eqLogic)) {
            log::add('tvremote', 'warning', '[sendBeginPairingAdb] Équipement introuvable :: MAC=' . $_mac);
            throw new Exception(__('Équipement introuvable (sauvegardez l\'équipement avant l\'appairage)', __FILE__));
        }

        if (!$eqLogic->getIsEnable()) {
            log::add('tvremote', 'error', '[sendBeginPairingAdb] Équipement désactivé :: ' . $eqLogic->getHumanName());
            throw new Exception(__('L\'équipement doit être activé pour procéder à l\'appairage ADB', __FILE__));
        }

        if ($eqLogic->getConfiguration('use_adb', 0) != 1) {
            log::add('tvremote', 'error', '[sendBeginPairingAdb] ADB non activé :: ' . $eqLogic->getHumanName());
            throw new Exception(__('L\'option "Activer ADB" doit être cochée pour procéder à l\'appairage', __FILE__));
        }

        $value = array(
            'cmd' => 'sendBeginPairingAdb',
            'mac' => $_mac,
            'host' => $_host
        );
        self::sendToDaemon($value);
        log::add('tvremote', 'info', '[sendBeginPairingAdb] Demande d\'appairage ADB envoyée :: MAC=' . $_mac . ' Host=' . $_host);
        return 'OK';
    }

    public static function createAndUpdTVRemoteFromScan($_data) {
        if (!isset($_data['mac'])) {
            event::add('jeedom::alert', array(
                'level' => 'danger',
                'page' => 'tvremote',
                'message' => __('[KO] Information manquante (MAC) pour créer l\'équipement', __FILE__),
            ));
            log::add('tvremote', 'error', '[FROM_SCAN] Information manquante (MAC) pour créer l\'équipement');
            return false;
        }

        $newtvremote = tvremote::byLogicalId($_data['mac'], 'tvremote');
        if (!is_object($newtvremote)) {
            log::add('tvremote', 'debug', '[FROM_SCAN] Objet non existant :: ' . $_data['friendly_name']);
            $eqLogic = new tvremote();
            $eqLogic->setLogicalId($_data['mac']);
            $eqLogic->setIsEnable(1);
            $eqLogic->setIsVisible(1);
            $eqLogic->setName($_data['friendly_name']);
            $eqLogic->setEqType_name('tvremote');
            $eqLogic->setCategory('multimedia', '1');
            $eqLogic->setConfiguration('name', $_data['name']);
            $eqLogic->setConfiguration('family', $_data['family']);
            $eqLogic->setConfiguration('friendly_name', $_data['friendly_name']);
            $eqLogic->setConfiguration('type', $_data['type']);
            $eqLogic->setConfiguration('host', $_data['host']);
            $eqLogic->setConfiguration('port', $_data['port']);
            $eqLogic->setConfiguration('lastscan', $_data['lastscan']);
            $eqLogic->setConfiguration('enable_ime', 1);
            $eqLogic->save();

            event::add('tvremote::scanResult', array(
                'friendly_name' => $_data['friendly_name'],
                'isNew' => 1
            ));
            log::add('tvremote', 'info', '[FROM_SCAN] TVRemote AJOUTE :: ' . $_data['friendly_name']);
            return $eqLogic;
        } else {
            log::add('tvremote', 'debug', '[FROM_SCAN] Objet déjà existant :: ' . $_data['friendly_name']);
            $newtvremote->setConfiguration('name', $_data['name']);
            $newtvremote->setConfiguration('family', $_data['family']);
            $newtvremote->setConfiguration('friendly_name', $_data['friendly_name']);
            $newtvremote->setConfiguration('type', $_data['type']);
            $newtvremote->setConfiguration('host', $_data['host']);
            $newtvremote->setConfiguration('port', $_data['port']);
            $newtvremote->setConfiguration('lastscan', $_data['lastscan']);
            $newtvremote->save();

            event::add('tvremote::scanResult', array(
                'friendly_name' => $_data['friendly_name'],
                'isNew' => 0
            ));
            log::add('tvremote', 'info', '[FROM_SCAN] TVRemote MAJ :: ' . $_data['friendly_name']);
            return $newtvremote;
        }
    }

    public static function sendOnStartTVRemoteToDaemon() {
        log::add('tvremote', 'info', '[SendOnStart] Envoi Equipements TVRemote Actifs');
        $i = 0;
        while ($i < 10) {
            $deamon_info = self::deamon_info();
            if ($deamon_info['state'] == 'ok') {
                break;
            }
            sleep(1);
            $i++;
        }
        if ($i >= 10) {
            log::add('tvremote', 'error', '[SendOnStart] Démon non lancé (>10s) :: KO');
            return false;
        }
        /** @var tvremote $eqLogic */
        foreach (self::byType('tvremote') as $eqLogic) {
            if ($eqLogic->getIsEnable()) {
                $eqLogic->enableTVRemoteToDaemon();

                // Also enable ADB if use_adb option is enabled
                $use_adb = $eqLogic->getConfiguration('use_adb', 0);
                if ($use_adb == 1) {
                    $eqLogic->enableADBToDaemon();
                }
            } else {
                $eqLogic->disableTVRemoteToDaemon();
                $eqLogic->disableADBToDaemon();
            }
        }
    }

    public function enableTVRemoteToDaemon() {
        $deamon_info = self::deamon_info();
        if ($deamon_info['state'] !== 'ok') {
            log::add('tvremote', 'debug', '[enableTVRemoteToDaemon] Démon non démarré, envoi ignoré pour ' . $this->getLogicalId());
            return;
        }
        if ($this->getLogicalId() !== '') {
            $value = array(
                'cmd' => 'addtvremote',
                'mac' => $this->getLogicalId(),
                'host' => $this->getConfiguration('host'),
                'port' => $this->getConfiguration('port'),
                'friendly_name' => $this->getConfiguration('friendly_name'),
                'enable_ime' => $this->getConfiguration('enable_ime', 1)
            );
            self::sendToDaemon($value);
        }
    }

    public function enableADBToDaemon() {
        $deamon_info = self::deamon_info();
        if ($deamon_info['state'] !== 'ok') {
            log::add('tvremote', 'debug', '[enableADBToDaemon] Démon non démarré, envoi ignoré pour ' . $this->getLogicalId());
            return;
        }
        if ($this->getLogicalId() !== '') {
            $value_adb = array(
                'cmd' => 'addtvremote_adb',
                'mac' => $this->getLogicalId(),
                'host' => $this->getConfiguration('host'),
                'friendly_name' => $this->getConfiguration('friendly_name'),
                'adb_paired' => $this->getConfiguration('adb_paired_status', 0),
                'adb_persistent_connection' => $this->getConfiguration('adb_persistent_connection', 0),
                'adb_idle_timeout' => $this->getConfiguration('adb_idle_timeout', 5)
            );
            self::sendToDaemon($value_adb);
        }
    }

    public function disableTVRemoteToDaemon() {
        $deamon_info = self::deamon_info();
        if ($deamon_info['state'] !== 'ok') {
            log::add('tvremote', 'debug', '[disableTVRemoteToDaemon] Démon non démarré, envoi ignoré pour ' . $this->getLogicalId());
            return;
        }
        if ($this->getLogicalId() !== '') {
            $value = array(
                'cmd' => 'removetvremote',
                'mac' => $this->getLogicalId(),
                'host' => $this->getConfiguration('host'),
                'port' => $this->getConfiguration('port'),
                'friendly_name' => $this->getConfiguration('friendly_name')
            );
            self::sendToDaemon($value);
        }
    }

    public function disableADBToDaemon() {
        $deamon_info = self::deamon_info();
        if ($deamon_info['state'] !== 'ok') {
            log::add('tvremote', 'debug', '[disableADBToDaemon] Démon non démarré, envoi ignoré pour ' . $this->getLogicalId());
            return;
        }
        if ($this->getLogicalId() !== '') {
            $value_adb = array(
                'cmd' => 'removetvremote_adb',
                'mac' => $this->getLogicalId(),
                'host' => $this->getConfiguration('host'),
                'friendly_name' => $this->getConfiguration('friendly_name')
            );
            self::sendToDaemon($value_adb);
        }
    }

    public static function createLogFiltersFile() {
        $path = dirname(__FILE__) . '/../../data/filters/logfilters.json';
        if (!file_exists($path)) {
            file_put_contents($path, '[]');
        }
    }

    public static function getLogFiltersFileContent() {
        $path = dirname(__FILE__) . '/../../data/filters/logfilters.json';
        if (!file_exists($path)) {
            return array();
        }
        return json_decode(file_get_contents($path), true) ?: array();
    }

    public static function saveLogFilters($filters) {
        $path = dirname(__FILE__) . '/../../data/filters/logfilters.json';
        if (file_put_contents($path, json_encode($filters, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
            throw new Exception(__('Impossible d\'enregistrer le fichier logfilters.json', __FILE__));
        }
    }

    /**
     * Message reçu du démon (callback jeetvremote.php). Chaque clé est traitée indépendamment : un même envoi groupé
     * peut porter des équipements découverts (devices) et des mises à jour temps réel (devicesRT).
     */
    public static function onDaemonMessage(array $_message) {
        log::add('tvremote', 'debug', '[CALLBACK] Received data: ' . self::maskSecrets(json_encode($_message)));
        $handled = false;
        if (isset($_message['scanState'])) {
            self::onScanState($_message['scanState']);
            $handled = true;
        }
        if (isset($_message['heartbeat'])) {
            if ($_message['heartbeat'] === 1) {
                log::add('tvremote', 'info', '[CALLBACK] tvremote Daemon Heartbeat (600s)');
            }
            $handled = true;
        }
        if (isset($_message['daemonStarted'])) {
            if ($_message['daemonStarted'] === 1) {
                log::add('tvremote', 'info', '[CALLBACK] Daemon Started');
                self::sendOnStartTVRemoteToDaemon();
            }
            $handled = true;
        }
        if (isset($_message['devices']) && is_array($_message['devices'])) {
            self::onDevicesDiscovered($_message['devices']);
            $handled = true;
        }
        if (isset($_message['devicesRT']) && is_array($_message['devicesRT'])) {
            self::onDevicesRealtime($_message['devicesRT']);
            $handled = true;
        }
        if (isset($_message['adb_shell_output_mac']) && (isset($_message['adb_shell_output_value']) || isset($_message['adb_shell_error']))) {
            self::onAdbShellOutput($_message);
            $handled = true;
        }
        if (isset($_message['PairingExc'])) {
            self::onTvRemoteNotPaired($_message);
            $handled = true;
        }
        if (isset($_message['tvremote_paired'])) {
            self::onTvRemotePairingResult($_message);
            $handled = true;
        }
        if (isset($_message['adb_paired'])) {
            self::onAdbPairingResult($_message);
            $handled = true;
        }
        if (isset($_message['adb_pairing_failed'])) {
            self::onAdbPairingFailed($_message);
            $handled = true;
        }
        if (!$handled) {
            log::add('tvremote', 'error', '[CALLBACK] unknown message received from daemon');
        }
    }

    private static function onScanState($_scanState) {
        $scanState = ($_scanState === 'scanOn') ? 'scanOn' : 'scanOff';
        log::add('tvremote', 'debug', '[CALLBACK] scanState = ' . $scanState);
        config::save('scanState', $scanState, 'tvremote');
        event::add('tvremote::scanState', array('scanState' => $scanState));
        if ($scanState === 'scanOff') {
            self::sendOnStartTVRemoteToDaemon();
        }
    }

    /** TV trouvées par le scan : chacune traitée à part, une erreur ne concerne qu'elle */
    private static function onDevicesDiscovered(array $_devices) {
        log::add('tvremote', 'debug', '[CALLBACK][Discovery] TVRemote Devices :: ' . count($_devices) . ' device(s) reçu(s)');
        foreach ($_devices as $data) {
            if (!is_array($data) || !isset($data['mac']) || !isset($data['scanmode']) || $data['scanmode'] !== 1) {
                continue;
            }
            try {
                $isNew = !is_object(self::byLogicalId($data['mac'], 'tvremote'));
                log::add('tvremote', 'debug', '[CALLBACK][Discovery] TVRemote ' . ($isNew ? 'NEW' : 'UPDATE') . ' détecté :: ' . $data['friendly_name'] . ' (' . $data['mac'] . ')');
                self::createAndUpdTVRemoteFromScan($data);
            } catch (\Throwable $e) {
                log::add('tvremote', 'error', '[CALLBACK][Discovery] ' . $data['mac'] . ' :: ' . self::maskSecrets($e->getMessage()));
            }
        }
    }

    /** Mises à jour temps réel : chacune traitée à part, une erreur ne concerne que son équipement */
    private static function onDevicesRealtime(array $_devices) {
        $macs = array_column($_devices, 'mac');
        log::add('tvremote', 'debug', '[CALLBACK] TVRemote Devices RealTime :: ' . count($_devices) . ' event(s) reçu(s) :: ' . implode(', ', $macs));
        foreach ($_devices as $data) {
            if (!is_array($data) || !isset($data['mac']) || !isset($data['realtime']) || $data['realtime'] !== 1) {
                continue;
            }
            if (!is_object(self::byLogicalId($data['mac'], 'tvremote'))) {
                continue;
            }
            try {
                self::realtimeUpdateDevice($data);
            } catch (\Throwable $e) {
                log::add('tvremote', 'error', '[CALLBACK][RealTime] ' . $data['mac'] . ' :: ' . self::maskSecrets($e->getMessage()));
            }
        }
    }

    /** Résultat (ou échec) d'une commande ADB Shell ; un échec (TV éteinte, connexion perdue…) est attendu : warning */
    private static function onAdbShellOutput(array $_message) {
        log::add('tvremote', 'debug', '[CALLBACK][ADB Shell Output] MAC :: ' . $_message['adb_shell_output_mac']);
        $eqLogic = self::byLogicalId($_message['adb_shell_output_mac'], 'tvremote');
        if (!is_object($eqLogic)) {
            return;
        }
        $error = (isset($_message['adb_shell_error']) && !empty($_message['adb_shell_error'])) ? self::maskSecrets($_message['adb_shell_error']) : '';
        $value = isset($_message['adb_shell_output_value']) ? $_message['adb_shell_output_value'] : '';
        if (isset($_message['adb_shell_output_cmd_id'])) {
            // Commande info ADB Shell personnalisée
            $cmd = cmd::byId($_message['adb_shell_output_cmd_id']);
            if (!is_object($cmd)) {
                log::add('tvremote', 'warning', '[CALLBACK][ADB Shell Output] Command not found :: cmd_id=' . $_message['adb_shell_output_cmd_id']);
                return;
            }
            if ($error !== '') {
                log::add('tvremote', 'warning', '[CALLBACK][ADB Shell Output] Error for cmd #' . $_message['adb_shell_output_cmd_id'] . ' (' . $eqLogic->getName() . ') :: ' . $error);
                return;
            }
            $eqLogic->checkAndUpdateCmd($cmd, $value);
            log::add('tvremote', 'info', '[CALLBACK][ADB Shell Output] Updated cmd #' . $_message['adb_shell_output_cmd_id'] . ' for ' . $eqLogic->getName() . ' [:100] :: ' . self::maskSecrets(substr($value, 0, 100)));
            return;
        }
        // Commande info adb_shell_output par défaut
        $cmd = $eqLogic->getCmd('info', 'adb_shell_output');
        if (!is_object($cmd)) {
            return;
        }
        if ($error !== '') {
            log::add('tvremote', 'warning', '[CALLBACK][ADB Shell Output] Error for ' . $eqLogic->getName() . ' :: ' . $error);
            return;
        }
        $cmd->event($value);
        log::add('tvremote', 'info', '[CALLBACK][ADB Shell Output] Updated for ' . $eqLogic->getName() . ' [:100] :: ' . self::maskSecrets(substr($value, 0, 100)));
    }

    /**
     * TV non appairée (ou appairage retiré sur la TV) : envoyé par le démon une fois par série de tentatives.
     * Statut d'appairage remis à 0, alerte et log en warning (état d'attente, pas une panne).
     */
    private static function onTvRemoteNotPaired(array $_message) {
        if (!isset($_message['pairing_mac'])) {
            log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing Exception :: [MAC] non défini !');
            return;
        }
        $eqLogic = self::byLogicalId($_message['pairing_mac'], 'tvremote');
        if (!is_object($eqLogic)) {
            log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing Exception :: Equipment not found in Jeedom :: ' . $_message['pairing_mac']);
            return;
        }
        $friendlyName = $eqLogic->getConfiguration('friendly_name', $eqLogic->getName());
        $host = isset($_message['pairing_host']) ? $_message['pairing_host'] : $eqLogic->getConfiguration('host');
        $reason = self::maskSecrets($_message['PairingExc']);
        $text = 'TV :: ' . $friendlyName . ' (' . $_message['pairing_mac'] . ' / ' . $host . ') :: ' . $reason;
        log::add('tvremote', 'warning', $text);
        event::add('jeedom::alert', array('level' => 'warning', 'page' => 'tvremote', 'message' => $text));
        if ($eqLogic->getConfiguration('tvremote_paired_status', 0) != 0) {
            $eqLogic->setConfiguration('tvremote_paired_status', 0);
            $eqLogic->save();
            log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing Status saved :: ' . $_message['pairing_mac'] . ' :: 0');
        }
        // Mise à jour du badge d'appairage seulement : l'alerte ci-dessus informe déjà l'utilisateur
        event::add('tvremote::tvremotePairingResult', array(
            'mac' => $_message['pairing_mac'],
            'friendly_name' => $friendlyName,
            'tvremote_paired' => 0,
            'message' => $reason,
            'auto_detected' => true
        ));
    }

    private static function onTvRemotePairingResult(array $_message) {
        if (!isset($_message['mac'])) {
            log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing Result :: [MAC] non défini !');
            return;
        }
        log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing Result :: ' . $_message['mac'] . ' :: ' . ($_message['tvremote_paired'] === 1 ? 'SUCCESS' : 'FAILED'));
        $eqLogic = self::byLogicalId($_message['mac'], 'tvremote');
        if (!is_object($eqLogic)) {
            log::add('tvremote', 'debug', '[CALLBACK] TVRemote Pairing :: Equipment not found in Jeedom :: ' . $_message['mac']);
            return;
        }
        $eqLogic->setConfiguration('tvremote_paired_status', $_message['tvremote_paired']);
        $eqLogic->save();
        $friendlyName = $eqLogic->getConfiguration('friendly_name', $eqLogic->getName());
        $message = isset($_message['message']) ? self::maskSecrets($_message['message']) : '';
        event::add('tvremote::tvremotePairingResult', array(
            'mac' => $_message['mac'],
            'friendly_name' => $friendlyName,
            'tvremote_paired' => $_message['tvremote_paired'],
            'message' => $message
        ));
        if ($message !== '') {
            log::add('tvremote', ($_message['tvremote_paired'] === 1) ? 'info' : 'warning', '[CALLBACK] TVRemote Pairing :: ' . $friendlyName . ' :: ' . $message);
        }
    }

    /** Résultat certain d'un appairage ADB (succès 1, refus sur la TV 0) : statut enregistré */
    private static function onAdbPairingResult(array $_message) {
        if (!isset($_message['mac'])) {
            log::add('tvremote', 'debug', '[CALLBACK] ADB Pairing Result :: [MAC] non défini !');
            return;
        }
        log::add('tvremote', 'debug', '[CALLBACK] ADB Pairing Result :: ' . $_message['mac'] . ' :: ' . ($_message['adb_paired'] === 1 ? 'SUCCESS' : 'FAILED'));
        $eqLogic = self::byLogicalId($_message['mac'], 'tvremote');
        if (!is_object($eqLogic)) {
            log::add('tvremote', 'debug', '[CALLBACK] ADB Pairing :: Equipment not found in Jeedom :: ' . $_message['mac']);
            return;
        }
        $eqLogic->setConfiguration('adb_paired_status', $_message['adb_paired']);
        $eqLogic->save();
        $friendlyName = $eqLogic->getConfiguration('friendly_name', $eqLogic->getName());
        $message = isset($_message['message']) ? self::maskSecrets($_message['message']) : '';
        event::add('tvremote::adbPairingResult', array(
            'mac' => $_message['mac'],
            'friendly_name' => $friendlyName,
            'adb_paired' => $_message['adb_paired'],
            'message' => $message,
            'auto_detected' => false
        ));
        if ($message !== '') {
            log::add('tvremote', ($_message['adb_paired'] === 1) ? 'info' : 'warning', '[CALLBACK] ADB Pairing :: ' . $friendlyName . ' :: ' . $message);
        }
    }

    /** Échec sans conclusion sur l'appairage ADB (TV injoignable, appairage déjà en cours…) : affiché, statut d'appairage inchangé */
    private static function onAdbPairingFailed(array $_message) {
        if (!isset($_message['mac'])) {
            log::add('tvremote', 'debug', '[CALLBACK] ADB Pairing Failed :: [MAC] non défini !');
            return;
        }
        $eqLogic = self::byLogicalId($_message['mac'], 'tvremote');
        if (!is_object($eqLogic)) {
            log::add('tvremote', 'debug', '[CALLBACK] ADB Pairing Failed :: Equipment not found in Jeedom :: ' . $_message['mac']);
            return;
        }
        $friendlyName = $eqLogic->getConfiguration('friendly_name', $eqLogic->getName());
        $message = isset($_message['message']) ? self::maskSecrets($_message['message']) : '';
        log::add('tvremote', 'warning', '[CALLBACK] ADB Pairing :: ' . $friendlyName . ' :: ' . $message);
        event::add('tvremote::adbPairingResult', array(
            'mac' => $_message['mac'],
            'friendly_name' => $friendlyName,
            'adb_paired' => null,
            'message' => $message,
            'auto_detected' => false
        ));
    }

    public static function realtimeUpdateDevice($_data) {
        if (!isset($_data['mac'])) {
            log::add('tvremote', 'error', '[REALTIME][REMOTE] Information manquante (MAC) pour mettre à jour l\'équipement');
            return false;
        }
        $rtdevice = tvremote::byLogicalId($_data['mac'], 'tvremote');
        if (!is_object($rtdevice)) {
            log::add('tvremote', 'error', '[REALTIME][REMOTE] Device non existant dans Jeedom');
            return false;
        } else {
            // Get friendly name for logs
            $friendlyName = $rtdevice->getConfiguration('friendly_name', $rtdevice->getName());

            // Auto-detect pairing status from device data
            $needsSave = false;
            $tvremoteStatusChanged = false;
            $adbStatusChanged = false;

            // Detect TVRemote pairing: if we receive device info (online=1, is_on exists), pairing is valid
            if (key_exists('online', $_data) && $_data['online'] === 1 && key_exists('is_on', $_data)) {
                $currentStatus = $rtdevice->getConfiguration('tvremote_paired_status', 0);
                if ($currentStatus == 0) {
                    log::add('tvremote', 'info', '[REALTIME][REMOTE] Détection Automatique :: TVRemote appairé et connecté pour ' . $friendlyName . ' - passage du statut à 1');
                    $rtdevice->setConfiguration('tvremote_paired_status', 1);
                    $needsSave = true;
                    $tvremoteStatusChanged = true;
                }
            }

            // Detect ADB pairing: if adb_connected=1, pairing is valid
            if (key_exists('adb_connected', $_data) && $_data['adb_connected'] === 1) {
                $currentStatus = $rtdevice->getConfiguration('adb_paired_status', 0);
                if ($currentStatus == 0) {
                    log::add('tvremote', 'info', '[REALTIME][REMOTE] Détection Automatique :: ADB appairé et connecté pour ' . $friendlyName . ' - passage du statut à 1');
                    $rtdevice->setConfiguration('adb_paired_status', 1);
                    $needsSave = true;
                    $adbStatusChanged = true;
                }
            }

            // Save configuration if pairing status was updated
            if ($needsSave) {
                $rtdevice->save();

                // Send JavaScript events to update UI
                if ($tvremoteStatusChanged) {
                    event::add('tvremote::tvremotePairingResult', array(
                        'mac' => $_data['mac'],
                        'friendly_name' => $friendlyName,
                        'tvremote_paired' => 1,
                        'message' => 'Appairage TVRemote Détecté',
                        'auto_detected' => true
                    ));
                }
                if ($adbStatusChanged) {
                    event::add('tvremote::adbPairingResult', array(
                        'mac' => $_data['mac'],
                        'friendly_name' => $friendlyName,
                        'adb_paired' => 1,
                        'message' => 'Appairage ADB Détecté',
                        'auto_detected' => true
                    ));
                }
            }

            $updatedFields = array();
            foreach ($rtdevice->getCmd('info') as $cmd) {
                $logicalId = $cmd->getLogicalId();
                if (key_exists($logicalId, $_data)) {
                    $cmd->event($_data[$logicalId]);
                    $updatedFields[] = $logicalId . '=' . $_data[$logicalId];
                } else {
                    continue;
                }
            }
            log::add('tvremote', 'debug', '[REALTIME][REMOTE] ' . $_data['mac'] . ' :: ' . implode(', ', $updatedFields));
        }
    }

    public static function actionTVRemote($mac = null, $action = null, $message = null, $options = null) {
        log::add('tvremote', 'debug', '[ActionTVRemote] Infos :: ' . self::maskSecrets($mac . ' / ' . $action . " / " . $message . " / options=" . $options));

        $value = array(
            'cmd' => 'action',
            'cmd_action' => $action,
            'value' => $message,
            'mac' => $mac,
            'options' => $options
        );

        log::add('tvremote', 'debug', '[ActionTVRemote] ArrayToSend :: ' . self::maskSecrets(json_encode($value)));
        self::sendToDaemon($value);
    }

    public static function customCmdDecoder($customCmd = null) {
        log::add('tvremote', 'debug', '[customCmdDecoder] CustomCmd :: ' . self::maskSecrets($customCmd));
        try {
            $data = json_decode("{" . $customCmd . "}", true);
            if (!is_array($data)) {
                // Saisie invalide (pas une liste "clé":"valeur") : refusée, ce n'est pas une panne
                log::add('tvremote', 'warning', '[customCmdDecoder] CustomCmd invalide (JSON attendu, ex. "action":"keycode","value":"KEYCODE_HOME") :: ' . self::maskSecrets($customCmd));
                return null;
            }
            log::add('tvremote', 'debug', '[customCmdDecoder] CustomCmd Data :: ' . self::maskSecrets(json_encode($data)));
            $resAction = '';
            $resCmd = array();
            $resOptions = array();

            # Commande et Valeur
            if (array_key_exists('action', $data)) {
                $resAction = $data['action'];
            }
            // Value is optional - only add if present
            if (array_key_exists('value', $data)) {
                $resCmd['message'] = $data['value'];
            }

            # Options
            $optionKeys = ['protocol'];
            foreach ($optionKeys as $key) {
                if (array_key_exists($key, $data)) {
                    $resOptions[$key] = $data[$key];
                }
            }

            // Only add title if there are options
            if (!empty($resOptions)) {
                $resCmd['title'] = substr(json_encode($resOptions), 1, -1);
                log::add('tvremote', 'debug', '[customCmdDecoder] CustomCmd Title :: ' . self::maskSecrets($resCmd['title']));
            }
            return [$resAction, $resCmd];
        } catch (\Throwable $e) {
            log::add('tvremote', 'error', '[customCmdDecoder] CustomCmd Decoder Exception :: ' . self::maskSecrets($e->getMessage()));
            return null;
        }
    }

    /* ************************ Static Methods : JEEDOM *************************** */

    /*
     * Fonction exécutée automatiquement toutes les minutes par Jeedom
    public static function cron() {

    }
    */


    /* Fonction exécutée automatiquement toutes les 5 minutes par Jeedom
    public static function cron5() {

    } 
    */


    /*
     * Fonction exécutée automatiquement toutes les 10 minutes par Jeedom
    public static function cron10() {

    }
    */

    /*
     * Fonction exécutée automatiquement toutes les 15 minutes par Jeedom
    public static function cron15() {

    }
    */

    /*
     * Fonction exécutée automatiquement toutes les 30 minutes par Jeedom
    public static function cron30() {

    }
    */

    /*
     * Fonction exécutée automatiquement toutes les heures par Jeedom
    public static function cronHourly() {

    }
    */

    /* Fonction exécutée automatiquement tous les jours par Jeedom
    public static function cronDaily() {
        
    }
    */

    // Fonction exécutée automatiquement après la sauvegarde (création ou mise à jour) de l'équipement
    public function postSave() {
        $orderCmd = 1;

        $cmd = $this->getCmd(null, 'refresh');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Rafraîchir', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('refresh');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'online');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('En Ligne', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('online');
            $cmd->setType('info');
            $cmd->setSubType('binary');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'adb_connected');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Connexion ADB', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('adb_connected');
            $cmd->setType('info');
            $cmd->setSubType('binary');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'is_on');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Power', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('is_on');
            $cmd->setType('info');
            $cmd->setSubType('binary');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(0);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }
        $power_cmd_id = $cmd->getId();

        $cmd = $this->getCmd(null, 'power_on');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Power On', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('power_on');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-volume-mute"></i>');
            $cmd->setValue($power_cmd_id);
            $cmd->setIsVisible(1);
            $cmd->setTemplate('dashboard', 'core::binaryDefault');
            $cmd->setTemplate('mobile', 'core::binaryDefault');
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'power_off');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Power Off', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('power_off');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-volume-off"></i>');
            $cmd->setValue($power_cmd_id);
            $cmd->setIsVisible(1);
            $cmd->setTemplate('dashboard', 'core::binaryDefault');
            $cmd->setTemplate('mobile', 'core::binaryDefault');
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'volume_level');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Volume', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('volume_level');
            $cmd->setType('info');
            $cmd->setSubType('numeric');
            $cmd->setUnite('%');
            $cmd->setConfiguration('minValue', 0);
            $cmd->setConfiguration('maxValue', 100);
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'core::tile');
            $cmd->setTemplate('mobile', 'core::tile');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'volume_muted');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Mute', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('volume_muted');
            $cmd->setType('info');
            $cmd->setSubType('binary');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(0);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }
        $mute_cmd_id = $cmd->getId();

        $cmd = $this->getCmd(null, 'mute_on');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Mute On', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('mute_on');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-volume-mute"></i>');
            $cmd->setValue($mute_cmd_id);
            $cmd->setIsVisible(1);
            $cmd->setTemplate('dashboard', 'core::toggle');
            $cmd->setTemplate('mobile', 'core::toggle');
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'mute_off');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Mute Off', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('mute_off');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-volume-off"></i>');
            $cmd->setValue($mute_cmd_id);
            $cmd->setIsVisible(1);
            $cmd->setTemplate('dashboard', 'core::toggle');
            $cmd->setTemplate('mobile', 'core::toggle');
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'menu');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Menu', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('menu');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-bars"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'volumedown');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Volume Down', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('volumedown');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-volume-down icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'volumeup');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Volume Up', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('volumeup');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-volume-up icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'tv');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('TV', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('tv');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-tv"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'info');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Info', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('info');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-info-circle"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'up');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Up', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('up');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-arrow-circle-up icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'settings');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Settings', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('settings');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-cogs"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'left');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Left', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('left');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-arrow-circle-left icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'center');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Center', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('center');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-dot-circle"></i>');
            $cmd->setDisplay('icon', '<i class="fas fa-check-circle"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'right');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Right', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('right');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-arrow-circle-right icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'back');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Back', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('back');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'down');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Down', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('down');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-arrow-circle-down icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'home');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Home', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('home');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-home"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'one');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('1', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('one');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'two');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('2', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('two');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'three');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('3', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('three');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'four');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('4', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('four');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'five');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('5', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('five');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'six');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('6', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('six');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'seven');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('7', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('seven');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'eight');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('8', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('eight');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'nine');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('9', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('nine');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'channel_down');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Channel -', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('channel_down');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-minus-square icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'zero');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('0', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('zero');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'channel_up');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Channel +', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('channel_up');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-plus-square icon_blue"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }


        $cmd = $this->getCmd(null, 'input');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Input', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('input');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'hdmi_1');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('HDMI 1', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('hdmi_1');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'hdmi_2');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('HDMI 2', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('hdmi_2');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'hdmi_3');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('HDMI 3', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('hdmi_3');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'hdmi_4');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('HDMI 4', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('hdmi_4');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            # $cmd->setDisplay('icon', '<i class="fas fa-reply"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_previous');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Previous', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_previous');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-step-backward"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_rewind');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Rewind', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_rewind');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-backward"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_play');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Play', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_play');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-play"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_pause');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Pause', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_pause');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-pause"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_stop');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Stop', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_stop');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-stop"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_forward');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Forward', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_forward');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('icon', '<i class="fas fa-forward"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'media_next');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Media Next', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('media_next');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setDisplay('icon', '<i class="fas fa-step-forward"></i>');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'oqee');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Free', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('oqee');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'oqee.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'youtube');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('YouTube', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('youtube');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'youtube.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'netflix');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Netflix', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('netflix');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'netflix.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'primevideo');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Prime Video', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('primevideo');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'primevideo.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'disneyplus');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Disney+', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('disneyplus');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'disneyplus.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'mycanal');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('My Canal', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('mycanal');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'mycanal.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'plex');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Plex', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('plex');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'plex.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'appletv');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Apple TV', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('appletv');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'appletv.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'orangetv');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Orange TV', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('orangetv');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'orangetv.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'molotov');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Molotov TV', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('molotov');
            $cmd->setType('action');
            $cmd->setSubType('other');
            $cmd->setConfiguration('type', 'application');
            $cmd->setConfiguration('image', 'molotov.png');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setTemplate('dashboard', 'tvremote::tvremote-app');
            $cmd->setTemplate('mobile', 'tvremote::tvremote-app');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'current_app');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Current App', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('current_app');
            $cmd->setType('info');
            $cmd->setSubType('string');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'updatelasttime');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Update LastTime', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('updatelasttime');
            $cmd->setType('info');
            $cmd->setSubType('string');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(1);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'updatelasttimets');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Update LastTime (TS)', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('updatelasttimets');
            $cmd->setType('info');
            $cmd->setSubType('string');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(0);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'customcmd');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Custom Cmd', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('customcmd');
            $cmd->setType('action');
            $cmd->setSubType('message');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(0);
            $cmd->setDisplay('parameters', array("title_disable" => "1", "title_placeholder" => "Options", "message_placeholder" => "Custom Cmd"));
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'keycode');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Key Code', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('keycode');
            $cmd->setType('action');
            $cmd->setSubType('message');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineBefore', '1');
            $cmd->setIsVisible(0);
            $cmd->setDisplay('parameters', array("title_placeholder" => "Options", "message_placeholder" => "Key Code"));
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'appcode');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('App Code', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('appcode');
            $cmd->setType('action');
            $cmd->setSubType('message');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(0);
            $cmd->setDisplay('parameters', array("title_placeholder" => "Options", "message_placeholder" => "App Code"));
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'adbshell');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('ADB Shell', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('adbshell');
            $cmd->setType('action');
            $cmd->setSubType('message');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setDisplay('forceReturnLineAfter', '1');
            $cmd->setIsVisible(0);
            $cmd->setDisplay('parameters', array("title_disable" => "1", "title_placeholder" => "Options", "message_placeholder" => "ADB Command"));
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        $cmd = $this->getCmd(null, 'adb_shell_output');
        if (!is_object($cmd)) {
            $cmd = new tvremoteCmd();
            $cmd->setName(__('Sortie ADB Shell', __FILE__));
            $cmd->setEqLogic_id($this->getId());
            $cmd->setLogicalId('adb_shell_output');
            $cmd->setType('info');
            $cmd->setSubType('string');
            $cmd->setConfiguration('cmdType', 'plugin');
            $cmd->setIsVisible(0);
            $cmd->setOrder($orderCmd++);
            $cmd->save();
        } else {
            $orderCmd++;
        }

        if ($this->getIsEnable()) {
            $this->enableTVRemoteToDaemon();

            // Manage ADB based on use_adb option
            $use_adb = $this->getConfiguration('use_adb', 0);
            if ($use_adb == 1) {
                $this->enableADBToDaemon();
            } else {
                $this->disableADBToDaemon();
            }
        } else {
            $this->disableTVRemoteToDaemon();
            $this->disableADBToDaemon();
        }
    }

    // Fonction exécutée automatiquement avant la suppression de l'équipement
    public function preRemove() {
        $this->disableTVRemoteToDaemon();
        $this->disableADBToDaemon();
    }

    /**
     * Generate custom HTML widget for the remote control
     * This method renders a complete remote control interface instead of individual command widgets
     */
    public function toHtml($_version = 'dashboard') {
        $replace = $this->preToHtml($_version);
        if (!is_array($replace)) {
            return $replace;
        }
        $version = jeedom::versionAlias($_version);

        // Use standard template only
        $templatePath = dirname(__FILE__) . '/../template/' . $version . '/widget.standard.tvremote.html';

        if (!file_exists($templatePath)) {
            log::add('tvremote', 'error', '[toHtml] Template file not found: ' . $templatePath);
            return parent::toHtml($_version);
        }

        // Load template content
        $html = file_get_contents($templatePath);

        // Detect current theme
        $themeConfig = jeedom::getThemeConfig();
        $currentTheme = ($_version == 'mobile') ? $themeConfig['current_mobile_theme'] : $themeConfig['current_desktop_theme'];
        $isDarkTheme = (strpos(strtolower($currentTheme), 'dark') !== false || strpos(strtolower($currentTheme), 'night') !== false);

        // Replace placeholders
        $replace['#id#'] = $this->getId();
        $replace['#name#'] = $this->getName();
        $replace['#name_display#'] = $this->getName();
        $replace['#version#'] = $_version;
        $replace['#theme_class#'] = $isDarkTheme ? 'theme-dark' : 'theme-light';

        // Add ADB usage configuration
        $replace['#adb_used#'] = $this->getConfiguration('use_adb', '0');

        // Get command IDs and values for info commands
        $cmdMap = [
            'online' => ['id' => '', 'value' => '0'],
            'adb_connected' => ['id' => '', 'value' => '0'],
            'is_on' => ['id' => '', 'value' => '0'],
            'volume_level' => ['id' => '', 'value' => '0'],
            'volume_muted' => ['id' => '', 'value' => '0'],
            'current_app' => ['id' => '', 'value' => '-'],
            'updatelasttime' => ['id' => '', 'value' => ''],
            'adb_shell_output' => ['id' => '', 'value' => '']
        ];

        foreach ($cmdMap as $logicalId => $data) {
            $cmd = $this->getCmd('info', $logicalId);
            if (is_object($cmd)) {
                $cmdMap[$logicalId]['id'] = $cmd->getId();
                $cmdMap[$logicalId]['value'] = $cmd->execCmd();
            }
        }

        // Add command IDs, values and dates to replace array
        foreach ($cmdMap as $logicalId => $data) {
            $cmd = $this->getCmd('info', $logicalId);
            $replace['#' . $logicalId . '_id#'] = $data['id'];
            $replace['#' . $logicalId . '_value#'] = $data['value'];

            // Add dates for tooltips
            if (is_object($cmd)) {
                $replace['#' . $logicalId . '_valueDate#'] = $cmd->getValueDate();
                $replace['#' . $logicalId . '_collectDate#'] = $cmd->getCollectDate();
            } else {
                $replace['#' . $logicalId . '_valueDate#'] = '';
                $replace['#' . $logicalId . '_collectDate#'] = '';
            }
        }

        // Get IDs for action commands (navigation, volume, etc.)
        $actionLogicalIds = [
            'up',
            'down',
            'left',
            'right',
            'center',
            'menu',
            'volumeup',
            'volumedown',
            'tv',
            'back',
            'home',
            'settings',
            'one',
            'two',
            'three',
            'four',
            'five',
            'six',
            'seven',
            'eight',
            'nine',
            'zero',
            'channel_up',
            'channel_down',
            'input',
            'hdmi_1',
            'hdmi_2',
            'hdmi_3',
            'hdmi_4',
            'previous',
            'rewind',
            'play',
            'pause',
            'stop',
            'forward',
            'next',
            'mute_on',
            'mute_off',
            'power_on',
            'power_off',
            'keycode',
            'appcode',
            'adbshell'
        ];

        foreach ($actionLogicalIds as $logicalId) {
            $cmd = $this->getCmd('action', $logicalId);
            if (is_object($cmd)) {
                $replace['#' . $logicalId . '_id#'] = $cmd->getId();

                // Add visibility class for advanced commands
                if (in_array($logicalId, ['keycode', 'appcode', 'adbshell'])) {
                    $replace['#' . $logicalId . '_visible_class#'] = $cmd->getIsVisible() ? 'visible' : '';
                }

                // Add visibility class for HDMI commands
                if (in_array($logicalId, ['hdmi_1', 'hdmi_2', 'hdmi_3', 'hdmi_4'])) {
                    $replace['#' . $logicalId . '_visible_class#'] = $cmd->getIsVisible() ? '' : 'hidden-cmd';
                }
            } else {
                $replace['#' . $logicalId . '_id#'] = '';
                if (in_array($logicalId, ['keycode', 'appcode', 'adbshell'])) {
                    $replace['#' . $logicalId . '_visible_class#'] = '';
                }
                if (in_array($logicalId, ['hdmi_1', 'hdmi_2', 'hdmi_3', 'hdmi_4'])) {
                    $replace['#' . $logicalId . '_visible_class#'] = 'hidden-cmd';
                }
            }
        }

        // Add visibility class for adb_shell_output info command
        $adbOutputCmd = $this->getCmd('info', 'adb_shell_output');
        $replace['#adb_shell_output_visible_class#'] = (is_object($adbOutputCmd) && $adbOutputCmd->getIsVisible()) ? 'visible' : '';

        // Show advanced commands block only if at least one command is visible
        $hasVisibleAdvancedCmd = false;
        foreach (['keycode', 'appcode', 'adbshell'] as $logicalId) {
            $cmd = $this->getCmd('action', $logicalId);
            if (is_object($cmd) && $cmd->getIsVisible()) {
                $hasVisibleAdvancedCmd = true;
                break;
            }
        }
        if (!$hasVisibleAdvancedCmd && is_object($adbOutputCmd) && $adbOutputCmd->getIsVisible()) {
            $hasVisibleAdvancedCmd = true;
        }
        $replace['#advanced_commands_display#'] = $hasVisibleAdvancedCmd ? 'block' : 'none';

        // Get refresh command ID
        $refreshCmd = $this->getCmd('action', 'refresh');
        $replace['#refresh_id#'] = is_object($refreshCmd) ? $refreshCmd->getId() : '';

        // Generate custom ADB Shell commands HTML
        $customCmds = [];

        // Collect action commands with cmdType = adb-shell
        foreach ($this->getCmd('action') as $cmd) {
            if ($cmd->getConfiguration('cmdType') === 'adb-shell' && $cmd->getIsVisible()) {
                $customCmds[] = $cmd;
            }
        }

        // Collect info commands with cmdType = adb-shell
        foreach ($this->getCmd('info') as $cmd) {
            if ($cmd->getConfiguration('cmdType') === 'adb-shell' && $cmd->getIsVisible()) {
                $customCmds[] = $cmd;
            }
        }

        // Sort by order
        usort($customCmds, function ($a, $b) {
            return $a->getOrder() - $b->getOrder();
        });

        // Generate HTML for custom action commands
        $customActionsHtml = '';
        foreach ($customCmds as $cmd) {
            if ($cmd->getType() === 'action') {
                $icon = $cmd->getDisplay('icon', '<i class="fas fa-terminal"></i>');
                $cmdName = $cmd->getName();
                $customActionsHtml .= '<button class="custom-action-btn cmd" data-type="action" data-subtype="' . $cmd->getSubType() . '" data-cmd_id="' . $cmd->getId() . '" title="' . $cmdName . '">';
                $customActionsHtml .= $icon;
                $customActionsHtml .= '</button>' . "\n";
            }
        }
        $replace['#custom_actions_html#'] = $customActionsHtml;
        $replace['#custom_actions_visible#'] = !empty($customActionsHtml) ? 'visible' : '';

        // Generate HTML for custom info commands with their refresh buttons
        $customInfosHtml = '';
        foreach ($customCmds as $cmd) {
            if ($cmd->getType() === 'info') {
                $cmdName = $cmd->getName();
                $cmdId = $cmd->getId();
                $cmdValue = $cmd->execCmd();
                $valueDate = $cmd->getValueDate();
                $collectDate = $cmd->getCollectDate();

                // Format tooltip (HTML for dashboard, text for mobile)
                if ($_version === 'dashboard') {
                    $tooltip = '<i>' . htmlspecialchars($cmdName, ENT_QUOTES) . '<br>Date de valeur : ' . htmlspecialchars($valueDate, ENT_QUOTES) . '<br>Date de collecte : ' . htmlspecialchars($collectDate, ENT_QUOTES) . '<br><br>' . htmlspecialchars($cmdValue, ENT_QUOTES) . '</i>';
                } else {
                    $tooltip = htmlspecialchars($cmdName, ENT_QUOTES) . ' || Date valeur : ' . htmlspecialchars($valueDate, ENT_QUOTES) . ' || Date collecte : ' . htmlspecialchars($collectDate, ENT_QUOTES);
                }

                // Find associated refresh command
                $refreshCmdId = '';
                foreach ($this->getCmd('action') as $refreshCmd) {
                    if (
                        $refreshCmd->getConfiguration('cmdType') === 'refresh-cmd' &&
                        $refreshCmd->getConfiguration('cmdToRefresh') == $cmdId
                    ) {
                        $refreshCmdId = $refreshCmd->getId();
                        break;
                    }
                }

                $customInfosHtml .= '<div class="custom-info-item">';
                $customInfosHtml .= '<span class="custom-info-label">' . $cmdName . ':</span>';
                $customInfosHtml .= '<span class="custom-info-value">';
                $customInfosHtml .= '<span class="cmdValue cmd" data-type="info" data-subtype="' . $cmd->getSubType() . '" data-cmd_id="' . $cmdId . '" data-cmd-name="' . htmlspecialchars($cmdName, ENT_QUOTES) . '" title="' . $tooltip . '">' . $cmdValue . '</span>';
                $customInfosHtml .= '</span>';
                if (!empty($refreshCmdId)) {
                    $customInfosHtml .= '<span class="custom-refresh-btn cmd cursor" data-type="action" data-subtype="other" data-cmd_id="' . $refreshCmdId . '" title="Rafraîchir ' . $cmdName . '">';
                    $customInfosHtml .= '<i class="fas fa-sync-alt"></i>';
                    $customInfosHtml .= '</span>';
                }
                $customInfosHtml .= '</div>' . "\n";
            }
        }
        $replace['#custom_infos_html#'] = $customInfosHtml;
        $replace['#custom_infos_display#'] = !empty($customInfosHtml) ? 'block' : 'none';

        // Generate HTML for custom action commands (ACTIONS SECOND)
        $customActionsHtml = '';
        foreach ($customCmds as $cmd) {
            if ($cmd->getType() === 'action') {
                $icon = $cmd->getDisplay('icon', '<i class="fas fa-terminal"></i>');
                $cmdName = $cmd->getName();
                $customActionsHtml .= '<button class="custom-action-btn cmd" data-type="action" data-subtype="' . $cmd->getSubType() . '" data-cmd_id="' . $cmd->getId() . '" title="' . $cmdName . '">';
                $customActionsHtml .= $icon;
                $customActionsHtml .= '</button>' . "\n";
            }
        }
        $replace['#custom_actions_html#'] = $customActionsHtml;
        $replace['#custom_actions_display#'] = !empty($customActionsHtml) ? 'flex' : 'none';

        // Set visibility flag for custom commands section
        $replace['#custom_commands_display#'] = (count($customCmds) > 0) ? 'block' : 'none';

        // Set global visibility flag: visible if advanced commands OR custom commands are visible
        $replace['#all_commands_display#'] = ($hasVisibleAdvancedCmd || count($customCmds) > 0) ? 'block' : 'none';

        // Generate apps HTML
        $appsHtml = '';
        $appLogicalIds = ['oqee', 'youtube', 'netflix', 'primevideo', 'disneyplus', 'mycanal', 'plex', 'appletv', 'orangetv', 'molotov'];
        foreach ($appLogicalIds as $logicalId) {
            $cmd = $this->getCmd('action', $logicalId);
            if (is_object($cmd) && $cmd->getIsVisible()) {
                $imgSrc = $cmd->getConfiguration('image', $logicalId . '.png');
                $appsHtml .= '<button class="app-btn cmd" data-type="action" data-subtype="other" data-cmd_id="' . $cmd->getId() . '" data-logical_id="' . $logicalId . '" title="' . $cmd->getName() . '">';
                $appsHtml .= '<img src="plugins/tvremote/data/images/' . $imgSrc . '" alt="' . $cmd->getName() . '">';
                $appsHtml .= '</button>' . "\n";
            }
        }
        $replace['#apps_html#'] = $appsHtml;

        // Replace all placeholders in the template
        foreach ($replace as $key => $value) {
            $html = str_replace($key, $value, $html);
        }

        return $html;
    }
}

class tvremoteCmd extends cmd {

    /* **************************Attributs****************************** */

    public static $_widgetPossibility = array('custom' => true);

    /**
     * Refresh an info command by executing its ADB Shell command
     * Similar to SSH-Manager refreshInfo()
     */
    public function refreshInfo() {
        if ($this->getType() != 'info' || trim($this->getConfiguration('adb-shell-command')) == '') {
            log::add('tvremote', 'warning', '[' . $this->getEqLogic()->getName() . '][' . $this->getName() . '] Refresh :: Type not info or ADB Shell Command empty');
            return;
        }

        log::add('tvremote', 'debug', '[' . $this->getEqLogic()->getName() . '][' . $this->getName() . '] Refreshing info command');
        $this->getEqLogic()->checkAndUpdateCmd($this, $this->execute());
    }

    // Exécution d'une commande
    public function execute($_options = array()) {
        $eqLogic = $this->getEqLogic();
        $logicalId = $this->getLogicalId();

        log::add('tvremote', 'debug', '[CMD] LogicalId :: ' . $logicalId);

        if ($this->getType() === "action") {
            // Check if this is a custom ADB Shell command
            $adbShellCommand = $this->getConfiguration('adb-shell-command', '');
            if (!empty(trim($adbShellCommand))) {
                log::add('tvremote', 'debug', '[CMD] Custom ADB Shell Command :: ' . tvremote::maskSecrets($adbShellCommand));
                $deviceMAC = $eqLogic->getLogicalId();
                if (isset($deviceMAC)) {
                    // Force protocol to ADB for custom shell commands
                    $options = '"protocol":"adb"';
                    tvremote::actionTVRemote($deviceMAC, 'shell', $adbShellCommand, $options);
                    return true;
                }
            }

            // Check if this is a refresh command for a specific info command
            $cmdToRefresh = $this->getConfiguration('cmdToRefresh', '');
            if (!empty($cmdToRefresh)) {
                /** @var tvremoteCmd $cmd */
                $cmd = cmd::byId($cmdToRefresh);
                if (is_object($cmd)) {
                    log::add('tvremote', 'info', '[' . $eqLogic->getName() . '][' . $cmd->getName() . '] ' . __('Refresh de la commande', __FILE__));
                    $cmd->refreshInfo();
                    return;
                }
            }

            // Gestion de customcmd en premier
            if (in_array($logicalId, ["customcmd"])) {
                if (isset($_options['message'])) {
                    log::add('tvremote', 'debug', '[CMD] ' . $logicalId . ' :: ' . tvremote::maskSecrets(json_encode($_options)));
                    $decoded = tvremote::customCmdDecoder($_options['message']);
                    if ($decoded !== null) {
                        [$logicalId, $_options] = $decoded;
                        log::add('tvremote', 'debug', '[CMD] ' . $logicalId . ' (Custom Decoded Message) :: ' . tvremote::maskSecrets(json_encode($_options)));
                    } else {
                        log::add('tvremote', 'warning', '[CMD] Échec du décodage de customcmd');
                        return false;
                    }
                } else {
                    log::add('tvremote', 'debug', '[CMD] Il manque un paramètre pour lancer la commande ' . $logicalId);
                    return false;
                }
            }

            // Extraire message et title (options) des options, comme dans TTSCast
            $message = isset($_options['message']) ? $_options['message'] : null;
            $options = isset($_options['title']) ? $_options['title'] : null;

            if (in_array($logicalId, ["keycode", "appcode", "adbshell"])) {
                log::add('tvremote', 'debug', '[CMD] ' . $logicalId . ' :: ' . tvremote::maskSecrets(json_encode($_options)));
                $deviceMAC = $eqLogic->getLogicalId();
                if (isset($deviceMAC) && isset($message)) {
                    // Pour adbshell, forcer protocol=adb et changer logicalId en shell
                    if ($logicalId === "adbshell") {
                        $logicalId = "shell";
                        // Ajouter protocol:adb aux options si pas déjà présent
                        if (empty($options)) {
                            $options = '"protocol":"adb"';
                        } else {
                            // Vérifier si protocol est déjà défini
                            if (strpos($options, '"protocol"') === false) {
                                $options = '"protocol":"adb",' . $options;
                            }
                        }
                    }
                    tvremote::actionTVRemote($deviceMAC, $logicalId, $message, $options);
                } else {
                    log::add('tvremote', 'debug', '[CMD - Key/App Code] Il manque un paramètre pour lancer la commande ' . $logicalId);
                }
            } elseif (in_array($logicalId, ["volumedown", "volumeup", "power_on", "power_off", "up", "down", "left", "right", "center", "mute_on", "mute_off", "back", "home", "menu", "tv", "channel_up", "channel_down", "info", "settings", "input", "hdmi_1", "hdmi_2", "hdmi_3", "hdmi_4", "oqee", "youtube", "netflix", "primevideo", "disneyplus", "mycanal", "plex", "appletv", "orangetv", "molotov", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine", "zero", "media_next", "media_stop", "media_pause", "media_play", "media_rewind", "media_forward", "media_previous", "shell"])) {
                log::add('tvremote', 'debug', '[CMD] ' . $logicalId . ' :: ' . tvremote::maskSecrets(json_encode($_options)));
                $deviceMAC = $eqLogic->getLogicalId();
                if (isset($deviceMAC)) {
                    // Pour shell, le message est requis
                    if ($logicalId === "shell") {
                        if (isset($message)) {
                            tvremote::actionTVRemote($deviceMAC, $logicalId, $message, $options);
                        } else {
                            log::add('tvremote', 'debug', '[CMD - Shell] Il manque le paramètre message pour la commande shell');
                        }
                    } else {
                        tvremote::actionTVRemote($deviceMAC, $logicalId, null, $options);
                    }
                }
            } elseif (in_array($logicalId, ["refresh"])) {
                log::add('tvremote', 'debug', '[CMD] ' . $logicalId . ' :: ' . tvremote::maskSecrets(json_encode($_options)));
                // Refresh all info commands with custom ADB Shell commands
                foreach ($eqLogic->getCmd('info') as $cmd) {
                    $adbShellCommand = $cmd->getConfiguration('adb-shell-command', '');
                    if (!empty(trim($adbShellCommand))) {
                        log::add('tvremote', 'info', '[' . $eqLogic->getName() . '][' . $cmd->getName() . '] Refresh All');
                        /** @var tvremoteCmd $cmd */
                        $cmd->refreshInfo();
                    }
                }
            } else {
                throw new Exception(__('Commande Action non implémentée actuellement', __FILE__));
            }
        } elseif ($this->getType() === "info") {
            // Handle info commands with custom ADB Shell commands
            $adbShellCommand = $this->getConfiguration('adb-shell-command', '');
            if (!empty(trim($adbShellCommand))) {
                log::add('tvremote', 'debug', '[CMD-INFO] Custom ADB Shell Info :: ' . tvremote::maskSecrets($adbShellCommand));
                $deviceMAC = $eqLogic->getLogicalId();
                if (isset($deviceMAC)) {
                    $options = '"protocol":"adb","cmd_id":"' . $this->getId() . '"';
                    tvremote::actionTVRemote($deviceMAC, 'shell', $adbShellCommand, $options);
                    // The result will be updated via jeetvremote.php callback
                    return $this->execCmd();
                }
            }
            throw new Exception(__('Commande Info non implémentée actuellement', __FILE__));
        } else {
            throw new Exception(__('Commande non implémentée actuellement', __FILE__));
        }
        return true;
    }
}

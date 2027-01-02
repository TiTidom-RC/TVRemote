import logging
import os
import re

SECRET_MASK = 'sEcReT'

# Noms secrets, seuls ou en fin de nom composé : password, mqtt_password, accessToken, mqttPass…
_SECRET_NAMES = (r'\w*(?:(?:api|private|secret|access)[_-]?key|token|secret|password|passwd|passphrase|pwd|code_?verifier)'
                 r'|(?:\w*(?:_|(?-i:[a-z](?=P))))?pass')
_NAME = r'\b(?:' + _SECRET_NAMES + ')'
# Les plus courants, noms entiers : pour les écritures avec espaces (« password : abc »), où rien ne distingue un mot de passe d'une phrase
_COMMON_NAME = r'(?<!\[)\b(?:(?:access_?|refresh_?|mcp_?)?token|api[_-]?key|client_?secret|code_?verifier|password|passwd|passphrase|pass|pwd)'
_NOT_SECRET = r"""(?!(?:null|true|false|none)(?:[\s&,;)\]}"'\\]|$))"""
# Valeur sans guillemets, jusqu'à un séparateur ou un guillemet échappé ou non ; une suite de \ est lue d'un bloc (temps linéaire)
_VALUE = r"""(?:[^\s&,}\\"']|\\+(?![\\"']))++"""
# Début d'une URL, ancré en début de mot : sans cela, temps quadratique sur un long texte à points
_SCHEME = r'(?<![a-z0-9+.-])[a-z][a-z0-9+.-]*:(?:\\?/){2}'

# Règles de masquage des secrets, uniques côté Python (miroir de tvremote::maskSecrets côté PHP) : toute nouvelle donnée
# sensible est ajoutée ici, des deux côtés, plutôt que masquée au cas par cas.
_SECRET_RULES = [
    # Identifiants dans une URL, y compris échappée en JSON : l'URL reste lisible (avant la règle des noms, « token:… » pouvant être un identifiant)
    (re.compile('(' + _SCHEME + r''')[^\s/?#"'@:\\]+:[^\s/?#"']*@''', re.IGNORECASE | re.ASCII), r'\1uSeR:' + SECRET_MASK + r'@'),
    (re.compile('(' + _SCHEME + r''')[^\s/?#"':\\]+@''', re.IGNORECASE | re.ASCII), r'\1uSeR@'),
    (re.compile(r'(\bbearer\s+)' + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
    # Argument de la ligne de commande du démon
    (re.compile(r'''(--apikey\s+\\*["']?)''' + _VALUE, re.ASCII), r'\1' + SECRET_MASK),
    # Un nom secret et sa valeur, selon la forme écrite. Chaîne : "password":"abc", 'password' => 'abc', {'password': 'abc'}, ou \"password\":\"abc\" dans un JSON
    # contenu dans un autre. \2 : échappement du guillemet ouvrant ; un \ ou un guillemet de la valeur s'écrit alors \2\2\ suivi de ce
    # caractère. Lue jusqu'au guillemet fermant, ou jusqu'à la fin d'un texte coupé
    (re.compile('(' + _NAME + r'''#?\\*["']?\s*(?::|=>?)\s*(\\*)(["']))(?=\S)(?:\2\2\\[\\"']|(?!\2\3).)++''', re.IGNORECASE | re.ASCII | re.DOTALL), r'\1' + SECRET_MASK),
    # Nombre : "token":123, remplacé par une chaîne ; ni 0 ni 1 (oui ou non), ni une quantité ("maxToken":4096)
    (re.compile(r'(\b(?!(?:max|min|nb)(?-i:[_A-Z]))(?:' + _SECRET_NAMES + r''')#?(\\*["'])\s*:\s*)''' + _NOT_SECRET
                + r'(?![01](?![\w.+-]))[\w.+-]+', re.IGNORECASE | re.ASCII), r'\1\2' + SECRET_MASK + r'\2'),
    # Valeur collée, sans guillemets : pwd=abc, token: abc
    (re.compile('(' + _NAME + r'(?:=|:\s+))' + _NOT_SECRET + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
    # Autres écritures sans guillemets : password:abc, password : abc, password = abc ; ni « a::token::b », ni « == », ni du code ($x)
    (re.compile('(' + _COMMON_NAME + r'(?:\s*:(?!:)\s*|\s*=(?![=>])\s*))(?!\$)' + _NOT_SECRET + _VALUE, re.IGNORECASE | re.ASCII), r'\1' + SECRET_MASK),
]


def maskSecrets(text: str) -> str:
    """Texte avec les secrets masqués (clé API, tokens, mots de passe, identifiants d'URL) : pour un log, ou tout texte qui peut en contenir"""
    for pattern, repl in _SECRET_RULES:
        text = pattern.sub(repl, text)
    return text


class SecretMaskFilter(logging.Filter):
    """Masque en direct, avec maskSecrets(), les secrets pouvant apparaître dans les logs du démon ou de bibliothèques
    tierces : les logs sont lisibles par d'autres (support, agents IA)."""

    def filter(self, record: logging.LogRecord) -> bool:
        try:
            message = record.getMessage()
        except Exception:
            return True  # Message mal formé : laissé au handler, qui signale l'erreur de formatage
        redacted = maskSecrets(message)
        if redacted != message:
            record.msg = redacted
            record.args = ()
        if record.exc_info:
            # Le texte de l'exception n'est produit qu'au formatage, après les filtres : il est généré ici pour être masqué
            # (le Formatter réutilise exc_text s'il est déjà renseigné)
            if not record.exc_text:
                record.exc_text = logging.Formatter().formatException(record.exc_info)
            record.exc_text = maskSecrets(record.exc_text)
        if record.stack_info:
            record.stack_info = maskSecrets(record.stack_info)
        return True


class Utils():

    @staticmethod
    def convert_log_level(level='error'):
        """Niveau Jeedom vers niveau Python ; « Aucun » (none) et niveau inconnu : critical"""
        LEVELS = {'debug': logging.DEBUG,
                  'info': logging.INFO,
                  'notice': logging.WARNING,
                  'warning': logging.WARNING,
                  'error': logging.ERROR,
                  'critical': logging.CRITICAL,
                  'none': logging.CRITICAL}
        return LEVELS.get(level, logging.CRITICAL)

    @staticmethod
    def init_logger(level='error'):
        FORMAT = '[%(asctime)-15s][%(levelname)s] : %(message)s'
        logging.basicConfig(level=Utils.convert_log_level(level), format=FORMAT, datefmt="%Y-%m-%d %H:%M:%S")
        # Installé avec le logger, avant toute ligne de log, toujours actif (indépendant des filtres de logs configurables)
        secretFilter = SecretMaskFilter()
        for logHandler in logging.root.handlers:
            logHandler.addFilter(secretFilter)

    @staticmethod
    def write_pid(path):
        pid = str(os.getpid())
        logging.debug("[PID] Writing PID %s to %s", pid, path)
        # En une fois : Jeedom ne lit jamais un fichier incomplet
        temporary = f'{path}.{pid}'
        with open(temporary, 'w', encoding='ascii') as file:
            file.write(pid + '\n')
        os.replace(temporary, path)

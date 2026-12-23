""" Code PHP du plugin exécuté sans Jeedom, avec des classes du Core simulées (scripts de tests/php).
Ignorés si php n'est pas installé.
Lancement depuis resources/tvremoted :  python -m unittest discover -s tests -t . """

import os
import shutil
import subprocess
import unittest

PHP_DIR = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'php')


@unittest.skipUnless(shutil.which('php'), 'php non installé')
class PhpChecksTest(unittest.TestCase):
    def assertScriptPasses(self, name):
        result = subprocess.run(['php', os.path.join(PHP_DIR, name)], capture_output=True, text=True, timeout=30, check=False)
        self.assertEqual((result.returncode, result.stdout.strip()), (0, 'OK'), result.stdout + result.stderr)

    def testCustomCommandDecoding(self):
        self.assertScriptPasses('check_custom_cmd.php')

    def testInstallMessages(self):
        """ Messages d'activation et de mise à jour, sans effacer les autres messages du plugin """
        self.assertScriptPasses('check_install_messages.php')

    def testInstallCleanup(self):
        """ Mise à jour : fichiers de développement laissés par les anciennes versions supprimés """
        self.assertScriptPasses('check_install_cleanup.php')

    def testDaemonMessages(self):
        """ Callback du démon : clés traitées indépendamment, erreur limitée à son équipement, statuts d'appairage, niveaux de log """
        self.assertScriptPasses('check_daemon_message.php')

    def testSecretMasking(self):
        """ tvremote::maskSecrets masque comme maskSecrets du démon (mêmes exemples : tests/mask_secrets_cases.json) """
        self.assertScriptPasses('check_mask_secrets.php')


if __name__ == '__main__':
    unittest.main()

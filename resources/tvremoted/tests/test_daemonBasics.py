""" Socle du démon : module importable sans démarrer, nom d'appairage, filtres de logs.
Lancement depuis resources/tvremoted :  python -m unittest discover -s tests -t . """

import logging
import os
import re
import unittest

import tvremoted
from tests.helpers import newConfig


class DaemonImportTest(unittest.TestCase):
    def testImportDoesNotStartTheDaemon(self):
        """ Importé, le module ne lit pas la ligne de commande et ne crée ni configuration ni démon """
        self.assertFalse(hasattr(tvremoted, 'config'))
        self.assertFalse(hasattr(tvremoted, 'daemon'))


class ClientNameTest(unittest.TestCase):
    def testAccentsAndSpacesAreReplaced(self):
        self.assertEqual(newConfig(jeedomname='Maison Élodie').client_name, 'Plugin TVRemote :: Maison_Elodie')

    def testEmptyNameFallsBackToJeedom(self):
        self.assertEqual(newConfig(jeedomname='  ').client_name, 'Plugin TVRemote :: Jeedom')


class DefaultPortTest(unittest.TestCase):
    def read(self, relativePath):
        with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..', relativePath), encoding='utf-8') as file:
            return file.read()

    def testDefaultPortIsTheSameEverywhere(self):
        self.assertIn("const SOCKET_PORT = '61112';", self.read('core/class/tvremote.class.php'))
        self.assertIn('data-l1key="socketport" placeholder="61112"', self.read('plugin_info/configuration.php'))
        self.assertEqual(61112, newConfig().socket_port)

    def testInstallationOnlyFillsAnEmptyPort(self):
        """ Installation et mise à jour : un port déjà enregistré est gardé """
        install = self.read('plugin_info/install.php')
        writes = re.findall(r"if \(config::byKey\('socketport', 'tvremote'\) == ''\) \{\s+config::save\('socketport', tvremote::SOCKET_PORT, 'tvremote'\);", install)
        self.assertEqual((2, 2), (len(writes), install.count("config::save('socketport'")))


class PatternRemapFilterTest(unittest.TestCase):
    def setUp(self):
        self.logger = logging.getLogger('tests.remap')
        self.logger.setLevel(logging.INFO)
        self.addCleanup(self.logger.setLevel, logging.NOTSET)

    def record(self, message, level=logging.WARNING):
        return self.logger.makeRecord(self.logger.name, level, __file__, 0, message, (), None)

    def testDropRuleHidesTheMessage(self):
        remap = tvremoted.PatternRemapFilter([{'pattern': 'offline', 'level': 'drop'}])
        self.assertFalse(remap.filter(self.record('Cannot connect (device may be offline)')))

    def testMessageLoweredUnderTheLoggerLevelIsHidden(self):
        remap = tvremoted.PatternRemapFilter([{'pattern': 'offline', 'level': 'debug'}])
        self.assertFalse(remap.filter(self.record('Cannot connect (device may be offline)')))

    def testMessageRaisedIsKeptWithItsNewLevel(self):
        remap = tvremoted.PatternRemapFilter([{'pattern': 'Heartbeat', 'level': 'warning'}])
        record = self.record('[MAINLOOP] Heartbeat = 1', logging.INFO)
        self.assertTrue(remap.filter(record))
        self.assertEqual(record.levelname, 'WARNING')

    def testDisabledRuleIsIgnored(self):
        remap = tvremoted.PatternRemapFilter([{'pattern': 'offline', 'level': 'drop', 'enabled': False}])
        self.assertTrue(remap.filter(self.record('Cannot connect (device may be offline)')))


if __name__ == '__main__':
    unittest.main()

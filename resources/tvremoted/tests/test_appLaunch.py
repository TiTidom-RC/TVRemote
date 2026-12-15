""" Lancement des applications : les TV n'ouvrent plus un nom de paquet par le protocole Google TV (lien market://launch sans
application pour le recevoir) ; les commandes d'application envoient donc un lien. En ADB, un lien est ouvert par « am start »,
un nom de paquet par « monkey ».
Fausses TV (FakeRemote, FakeAdb), aucun réseau.
Lancement depuis resources/tvremoted :  python -m unittest discover -s tests -t . """

import asyncio
import shlex
import unittest

import tvremoted
from tests.helpers import FakeAdb, newConfig
from tests.test_powerMute import PowerMuteTestCase, action

APP_ACTIONS = ('oqee', 'youtube', 'netflix', 'primevideo', 'disneyplus', 'mycanal', 'plex', 'appletv', 'orangetv', 'molotov')


class AppLinksTest(unittest.TestCase):
    def testEveryAppCommandSendsALink(self):
        mapping = newConfig().key_mapping
        for app in APP_ACTIONS:
            with self.subTest(app=app):
                self.assertIn('://', mapping[app])

    def testLinksCheckedOnATv(self):
        mapping = newConfig().key_mapping
        self.assertEqual(mapping['mycanal'], 'mycanaltvlauncher://com.canal.android.canal/startapp')
        self.assertEqual(mapping['molotov'], 'molotov://')
        self.assertEqual(mapping['orangetv'], 'otvp://')


class AdbLaunchCommandTest(unittest.TestCase):
    def testLinkIsOpenedByTheTv(self):
        self.assertEqual(tvremoted.adb_launch_app_command('molotov://'), 'am start -a android.intent.action.VIEW -d molotov://')

    def testPackageStartsItsMainActivity(self):
        self.assertEqual(tvremoted.adb_launch_app_command('com.canal.android.canal'), 'monkey -p com.canal.android.canal 1')

    def testLinkIsPassedAsASingleShellArgument(self):
        link = 'molotov://deeplink?id=play&video_id=46'
        command = tvremoted.adb_launch_app_command(link)
        self.assertEqual(shlex.split(command)[-1], link)
        self.assertEqual(len(shlex.split(command)), 6)


class GoogleTvAppLaunchTest(PowerMuteTestCase):
    async def testAppCommandsSendTheirLink(self):
        remote = await self.addGoogleTv(is_on=True)
        for app in ('mycanal', 'molotov', 'orangetv'):
            await self.send(action(app))
        self.assertEqual(remote.keys, [('app', 'mycanaltvlauncher://com.canal.android.canal/startapp'),
                                       ('app', 'molotov://'), ('app', 'otvp://')])

    async def testAppCodeIsSentAsIs(self):
        remote = await self.addGoogleTv(is_on=True)
        await self.send(action('appcode', value='netflix://'))
        self.assertEqual(remote.keys, [('app', 'netflix://')])


class AdbAppLaunchTest(PowerMuteTestCase):
    async def runAdb(self, message):
        await self.send(message)
        await asyncio.sleep(0.05)
        return FakeAdb.allCommands()

    async def testAppCommandOpensItsLink(self):
        await self.addAdb()
        self.assertEqual(await self.runAdb(action('mycanal', 'adb')),
                         ['am start -a android.intent.action.VIEW -d mycanaltvlauncher://com.canal.android.canal/startapp'])

    async def testAppCodeWithAPackage(self):
        await self.addAdb()
        self.assertEqual(await self.runAdb(action('appcode', 'adb', 'com.canal.android.canal')), ['monkey -p com.canal.android.canal 1'])

    async def testAppCodeWithALink(self):
        await self.addAdb()
        self.assertEqual(await self.runAdb(action('appcode', 'adb', 'otvp://')), ['am start -a android.intent.action.VIEW -d otvp://'])


if __name__ == '__main__':
    unittest.main()

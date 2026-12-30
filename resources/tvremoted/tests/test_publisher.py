""" Envois du démon vers Jeedom : une connexion par requête, pour ne pas perdre un POST quand Apache ferme une connexion inactive.
Lancement depuis resources/tvremoted :  python -m unittest discover -s tests -t . """

import asyncio
import contextlib
import json
import unittest
from unittest import mock

import tvremoted
from jeedom.aio_connector import Publisher
from tests.helpers import newConfig


class ApacheLikeServer:
    """ Serveur HTTP qui propose de garder la connexion, puis la ferme sans répondre si une 2e requête y arrive : ce que voit le démon
    quand sa requête croise la fermeture par Apache (KeepAliveTimeout) """

    def __init__(self):
        self.connections = 0
        self.received = []

    async def __aenter__(self):
        self._server = await asyncio.start_server(self._handle, '127.0.0.1', 0)
        self.url = f'http://127.0.0.1:{self._server.sockets[0].getsockname()[1]}/cb'
        return self

    async def __aexit__(self, *_):
        self._server.close()
        await self._server.wait_closed()

    async def _handle(self, reader, writer):
        self.connections += 1
        answered = False
        try:
            while True:
                head = (await reader.readuntil(b'\r\n\r\n')).decode().lower()
                if answered:
                    break
                length = next(int(line.split(':')[1]) for line in head.split('\r\n') if line.startswith('content-length'))
                self.received.append((json.loads(await reader.readexactly(length)), 'x-api-key: key' in head))
                writer.write(b'HTTP/1.1 200 OK\r\nContent-Length: 11\r\nConnection: Keep-Alive\r\nKeep-Alive: timeout=5\r\n\r\n{"ok":true}')
                await writer.drain()
                answered = True
        except (asyncio.IncompleteReadError, ConnectionError):
            pass
        finally:
            writer.close()


class PublisherConnectionTest(unittest.IsolatedAsyncioTestCase):
    async def testEachRequestUsesItsOwnConnection(self):
        async with ApacheLikeServer() as server:
            publisher = Publisher(server.url, 'key')
            try:
                self.assertTrue(await publisher.test_callback())
                self.assertTrue(await publisher.send_to_jeedom({'a': 1}))
                self.assertTrue(await publisher.send_to_jeedom({'b': 2}))
                results = await asyncio.gather(*[publisher.send_to_jeedom({'c': i}) for i in range(5)])
            finally:
                await publisher.close()
        self.assertEqual(results, [True] * 5)
        self.assertEqual(server.connections, 8)
        # Clé API envoyée à chaque requête, chaque demande reçue une seule fois
        self.assertTrue(all(hasKey for _, hasKey in server.received))
        self.assertCountEqual([payload for payload, _ in server.received], [{'test': 1}, {'a': 1}, {'b': 2}] + [{'c': i} for i in range(5)])


class DaemonExitTest(unittest.IsolatedAsyncioTestCase):
    """ main() ferme la session vers Jeedom, que le démon se termine normalement, soit refusé par Jeedom ou s'arrête sur une erreur """

    async def runMain(self, **run):
        """ run : issue simulée du démon ; sans elle, vrai démarrage avec un Jeedom injoignable """
        daemon = tvremoted.TVRemoted(newConfig(callback='http://127.0.0.1:1/'))
        outcome = mock.patch.object(daemon, '_run', new=mock.AsyncMock(**run)) if run else contextlib.nullcontext()
        with outcome, mock.patch.object(tvremoted.Listener, 'open', new=mock.AsyncMock()):
            try:
                return await daemon.main()
            finally:
                self.assertTrue(daemon._jeedom_publisher._jeedom_session.closed)

    async def testNormalExit(self):
        self.assertEqual(await self.runMain(return_value=0), 0)

    async def testJeedomUnreachable(self):
        with self.assertLogs(level='ERROR'):
            self.assertEqual(await self.runMain(), 1)

    async def testError(self):
        with self.assertRaises(ValueError):
            await self.runMain(side_effect=ValueError('panne'))


if __name__ == '__main__':
    unittest.main()

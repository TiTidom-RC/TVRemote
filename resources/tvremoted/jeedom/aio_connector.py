import logging
import json
import asyncio
from typing import Callable, Awaitable
from collections.abc import Mapping, MutableMapping
import aiohttp

from .utils import maskSecrets


class Listener():
    """Ouvre le port d'écoute (open), puis appelle `on_message` avec chaque message reçu (dict) jusqu'à l'annulation de la tâche `listen`"""
    def __new__(cls, *args, **kwargs):
        if not hasattr(cls, 'instance'):
            cls.instance = super().__new__(cls)
        return cls.instance

    def __init__(self, socket_host: str, socket_port: int, on_message: Callable[[dict], Awaitable[None]]) -> None:
        self._socket_host = socket_host
        self._socket_port = socket_port
        self._on_message = on_message
        self._logger = logging.getLogger(__name__)
        self._server: asyncio.Server | None = None

    async def open(self) -> None:
        """Ouvre le port d'écoute. Lève OSError s'il est déjà pris."""
        self._server = await asyncio.start_server(self._handle_read, self._socket_host, port=self._socket_port)
        self._logger.info('[LISTENER] Listening on %s:%s', self._socket_host, self._socket_port)

    async def listen(self) -> None:
        """Traite les messages reçus, après `open`. À lancer dans une tâche."""
        if self._server is None:
            raise RuntimeError('Listener.open() must be called first')
        try:
            async with self._server:
                await self._server.serve_forever()
        except asyncio.CancelledError:
            self._logger.info("[LISTENER] Listening cancelled")

    async def _handle_read(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter):
        data = await reader.read()
        addr = writer.get_extra_info('peername')

        writer.close()
        self._logger.debug("[LISTENER] Close connection")
        await writer.wait_closed()
        try:
            message = json.loads(data.decode())
        except ValueError as e:  # UnicodeDecodeError et JSONDecodeError en héritent
            self._logger.warning("[LISTENER] Invalid message from %s (not JSON) :: %s", addr, e)
            return
        if not isinstance(message, dict):
            self._logger.warning("[LISTENER] Invalid message from %s (not a JSON object)", addr)
            return
        # Clé API jamais écrite dans le log (lisible par d'autres, par exemple des agents IA) : masquée ici, sans dépendre du filtre du log
        self._logger.debug("[LISTENER] Received %s from %s", maskSecrets(str(message)), addr)
        await self._on_message(message)

class Publisher():
    """This class allow to push information to Jeedom either immediately by calling function `send_to_jeedom` or in cycle by calling function `add_change`. For the "cycle" mode, a task must be created by calling `create_send_task` and awaited"""
    # Délai maximal d'un appel au callback : sans lui (5 min par défaut dans aiohttp), un Jeedom qui ne répond plus bloque
    # tout ce qui attend un envoi (connexion d'une TV, appairage, heartbeat, envois groupés)
    REQUEST_TIMEOUT = 30

    def __init__(self, callback_url: str, api_key: str, cycle: float = 0.5) -> None:
        # Une seule session, mais une connexion par requête : Apache ferme une connexion inactive après 5 s (KeepAliveTimeout), et un POST
        # envoyé au même moment est perdu (« Server disconnected »). aiohttp ne le rejoue pas, à raison : l'action a pu être exécutée.
        # Coût : moins de 1 ms par requête, et aucun processus Apache occupé pour rien après une salve.
        self._jeedom_session = aiohttp.ClientSession(headers={'X-Api-Key': api_key}, timeout=aiohttp.ClientTimeout(total=self.REQUEST_TIMEOUT),
                                                     connector=aiohttp.TCPConnector(force_close=True))
        self._callback_url = callback_url
        self._cycle = cycle if (cycle > 0 and cycle < 10) else 0.5
        self._logger = logging.getLogger(__name__)

        self.__changes = {}

    def create_send_task(self):
        """ Helper function to create the send task"""
        return asyncio.create_task(self._send_async())

    async def test_callback(self):
        """test_callback will return true if communication with Jeedom is successful or false otherwise"""
        try:
            async with self._jeedom_session.post(self._callback_url, json={'test': 1}, timeout=aiohttp.ClientTimeout(total=10)) as resp:
                if resp.status != 200:
                    self._logger.error("[PUBLISHER] Please check your network configuration page: %s-%s", resp.status, resp.reason)
                    return False
        except Exception as e:
            self._logger.error('[PUBLISHER] Callback error: %s. Please check your network configuration page', e)
            return False
        return True

    async def _send_async(self):
        self._logger.info("[PUBLISHER] Send async started")
        try:
            last_send_on_error = False
            while True:
                if len(self.__changes) > 0:
                    changes = self.__changes
                    self.__changes = {}

                    try:
                        await self.send_to_jeedom(changes)
                    except Exception as e:
                        if last_send_on_error:
                            self._logger.error("[PUBLISHER] error during send: %s", e)
                        else:
                            self._logger.debug("[PUBLISHER] first time error during send: %s", e)
                            last_send_on_error = True
                        await self.__merge_dict(self.__changes, changes)
                    else:
                        last_send_on_error = False
                await asyncio.sleep(self._cycle)
        except asyncio.CancelledError:
            self._logger.info("[PUBLISHER] Send async cancelled")

    async def close(self) -> None:
        """Ferme proprement la session aiohttp."""
        await self._jeedom_session.close()

    async def send_to_jeedom(self, payload):
        """
        Will immediately send the payload provided.
        return true or false if successful
        """
        self._logger.debug('[PUBLISHER] Send to jeedom :  %s', payload)
        async with self._jeedom_session.post(self._callback_url, json=payload) as resp:
            if resp.status != 200:
                self._logger.error('[PUBLISHER] Error on send request to jeedom, return %s-%s', resp.status, resp.reason)
                return False
        return True

    async def add_change(self, key: str, value):
        """
        Add a key/value pair to the payload of the next cycle, several level can be provided at once by separating key with `::`
        If a key already exists the value will be replaced by the newest
        """
        if key.find('::') != -1:
            tmp_changes = {}
            changes = value
            for k in reversed(key.split('::')):
                if k not in tmp_changes:
                    tmp_changes[k] = {}
                tmp_changes[k] = changes
                changes = tmp_changes
                tmp_changes = {}

            await self.__merge_dict(self.__changes, changes)
        else:
            self.__changes[key] = value

    async def __merge_dict(self, dic1: dict | MutableMapping, dic2: dict | Mapping) -> None:
        for key, val2 in dic2.items():
            val1 = dic1.get(key)  # returns None if v1 has no value for this key
            if isinstance(val1, MutableMapping) and isinstance(val2, Mapping):
                await self.__merge_dict(val1, val2)
            else:
                dic1[key] = val2

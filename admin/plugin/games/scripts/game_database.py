"""Open the configured game database for the Python maintenance jobs."""

from __future__ import annotations

import json
from pathlib import Path
import sqlite3
import subprocess


class DatabaseRow(dict):
    def __getitem__(self, key):
        if isinstance(key, int):
            return tuple(self.values())[key]
        return super().__getitem__(key)


class DatabaseResult:
    def __init__(self, response):
        self.rowcount = response['rowcount']
        self.rows = iter(DatabaseRow(row) for row in response['rows'])

    def __iter__(self):
        return self.rows

    def fetchone(self):
        return next(self.rows, None)


class MysqlConnection:
    def __init__(self):
        runtime = Path(__file__).with_name('runtime.php')
        self.process = subprocess.Popen(
            ['php', str(runtime), '--db-session'], stdin=subprocess.PIPE, stdout=subprocess.PIPE,
            encoding='utf-8', bufsize=1,
        )

    def request(self, operation, **arguments):
        self.process.stdin.write(json.dumps({'operation': operation, **arguments}) + '\n')
        self.process.stdin.flush()
        line = self.process.stdout.readline()
        if not line:
            raise RuntimeError('The PHP MySQL database session exited.')
        response = json.loads(line)
        if 'error' in response:
            raise RuntimeError(response['error'])
        return response

    def execute(self, sql, params=()):
        if sql == 'BEGIN':
            self.request('begin')
            return None
        return DatabaseResult(self.request('execute', sql=sql, params=params))

    def commit(self):
        self.request('commit')

    def rollback(self):
        self.request('rollback')

    def close(self):
        self.process.stdin.close()
        self.process.wait()
        self.process.stdout.close()


GameConnection = sqlite3.Connection | MysqlConnection
GameRow = sqlite3.Row | DatabaseRow


def open_game_database(runtime) -> GameConnection:
    if runtime['driver'] == 'mysql':
        return MysqlConnection()
    conn = sqlite3.connect(runtime['blogs'], timeout=30)
    conn.execute('ATTACH DATABASE ? AS game_store', (runtime['games'],))
    conn.row_factory = sqlite3.Row
    return conn

"""本番 Supabase（config.php の接続先）への小さなクライアント"""
import json
import os
import re
import urllib.parse
import urllib.request

CONFIG_PHP = os.environ.get(
    "BAZAAR_CONFIG_PHP",
    os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", "config.php"))

_text = open(CONFIG_PHP, encoding="utf-8").read()
_cfg = dict(re.findall(r"'([a-z_]+)'\s*=>\s*'([^']*)'", _text))
URL = _cfg["supabase_url"].rstrip("/")
KEY = _cfg["supabase_service_role_key"]


def request(method, path, body=None, headers=None):
    h = {"apikey": KEY, "Authorization": "Bearer " + KEY, "Accept": "application/json"}
    data = None
    if body is not None:
        data = json.dumps(body, ensure_ascii=False).encode("utf-8")
        h["Content-Type"] = "application/json; charset=utf-8"
    h.update(headers or {})
    req = urllib.request.Request(URL + path, data=data, method=method, headers=h)
    with urllib.request.urlopen(req, timeout=15) as r:
        raw = r.read().decode("utf-8")
        return json.loads(raw) if raw else None


def select(table, query):
    return request("GET", f"/rest/v1/{table}?" + urllib.parse.urlencode(query))


def insert(table, rows, upsert=False):
    prefer = "return=representation" + (",resolution=merge-duplicates" if upsert else "")
    return request("POST", f"/rest/v1/{table}", rows, {"Prefer": prefer})

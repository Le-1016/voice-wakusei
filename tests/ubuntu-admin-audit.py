#!/usr/bin/env python3
"""Ubuntu CLI integration check. Uses a new disposable Docker container."""
import hashlib
import hmac
import json
import re
import secrets
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SOURCE = "/var/www/html"
PASSWORD = "Audit8!" + secrets.token_hex(16)
SECRET = secrets.token_bytes(20)
MESSAGE = "Voice audit message " + secrets.token_hex(12)
WARNING = "Voice audit warning"

FIXTURE = r"""
require '/var/www/html/app/bootstrap.php';
require '/var/www/html/app/admin-totp.php';
$fixture=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
umask(0077);
if (file_put_contents('/var/lib/kurenai/admin-totp.key',random_bytes(32))!==32) throw new RuntimeException('fixture key');
$pw=hashpw($fixture['password']);
$users=$db->prepare('INSERT INTO users(id,public_id,nickname,password,role,created) VALUES(?,?,?,?,?,?)');
foreach ([[0,0,'Audit admin','admin'],[1,1,'Audit reporter','user'],[2,2,'Audit target','user']] as [$id,$public,$name,$role]) {
    $users->execute([$id,$public,$name,$pw,$role,time()]);
}
$db->exec("CREATE TABLE admin_totp(uid INTEGER PRIMARY KEY,secret TEXT NOT NULL,
    last_step INTEGER NOT NULL DEFAULT -1,recovery TEXT NOT NULL,
    failures INTEGER NOT NULL DEFAULT 0,window_start INTEGER NOT NULL DEFAULT 0)");
$stmt=$db->prepare("INSERT INTO admin_totp(uid,secret,recovery) VALUES(0,?,'[]')");
$stmt->execute([adminTotpEncrypt(hex2bin($fixture['secret']))]);
$db->exec("INSERT INTO rooms(id,name,owner,capacity,created) VALUES(1,'Audit room',2,5,1)");
$db->exec("INSERT INTO room_members VALUES(1,1,strftime('%s','now')),(1,2,strftime('%s','now'))");
$stmt=$db->prepare('INSERT INTO room_messages(id,room_id,uid,body,ts) VALUES(1,1,2,?,?)');
$stmt->execute([$fixture['message'],time()]);
"""

VERIFY = r"""
require '/var/www/html/app/bootstrap.php';
require '/var/www/html/app/voice-evidence.php';
$expected=stream_get_contents(STDIN);
$r=$db->query('SELECT evidence FROM reports WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$v=$db->query('SELECT sealed FROM ve_evidence WHERE report_id=1')->fetchColumn();
$w=$db->query('SELECT acknowledged_at,revoked_at,revoked_by FROM user_warnings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
if (!$r || $r['evidence']!==null || !is_string($v) || str_contains($v,$expected)
    || veOpen($v)['report']['actual_body']!==$expected || !$w
    || $w['acknowledged_at']===null || $w['revoked_at']===null || (int)$w['revoked_by']!==0) {
    throw new RuntimeException('report/evidence/warning persistence mismatch');
}
"""

class Inputs(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.values = {}
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        fields = dict(attrs)
        if tag == "input" and fields.get("type") == "hidden" and "name" in fields:
            self.values.setdefault(fields["name"], fields.get("value", ""))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Client:
    def __init__(self, origin):
        self.origin = origin
        self.cookies = {}
        self.http = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())

    def request(self, path, status, form=None):
        headers = {"Cookie": "; ".join(f"{k}={v}" for k, v in self.cookies.items())}
        request = urllib.request.Request(
            self.origin + path,
            None if form is None else urllib.parse.urlencode(form).encode(),
            headers,
        )
        try:
            response = self.http.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            if response.status != status:
                raise RuntimeError(f"{path}: expected {status}, got {response.status}")
            for value in response.headers.get_all("Set-Cookie", []):
                key, val = value.split(";", 1)[0].split("=", 1)
                if val and val != "deleted":
                    self.cookies[key] = val
                else:
                    self.cookies.pop(key, None)
            return response.read().decode("utf-8"), response.headers

    def login(self, public_id):
        page, _ = self.request("/?p=login", 200)
        _, headers = self.request("/?p=login", 303, {
            "csrf": Inputs(page).values["csrf"], "action": "login",
            "id": public_id, "password": PASSWORD,
        })
        return headers.get("Location")


def docker(*args, data=None):
    return subprocess.run(
        ["docker", *args], cwd=ROOT, input=data, text=True, encoding="utf-8",
        stdout=subprocess.PIPE, check=True,
    ).stdout.strip()


def otp(step):
    digest = hmac.digest(SECRET, step.to_bytes(8, "big"), hashlib.sha1)
    offset = digest[-1] & 15
    return f"{(int.from_bytes(digest[offset:offset+4], 'big') & 0x7fffffff) % 1000000:06d}"


def fresh_step():
    while int(time.time()) % 30 > 20:
        time.sleep(0.2)
    return int(time.time()) // 30


def require(condition, label):
    if not condition:
        raise RuntimeError(label)
    print(f"PASS {label}", flush=True)


def check(origin):
    reporter, target, admin = [Client(origin) for _ in range(3)]
    reporter.login("000001")
    target.login("000002")
    reporter.request("/admin.php", 404)
    reporter.request("/admin.php", 404, {"action": "voice_evidence_query"})
    reporter.request("/admin-warnings.php", 404)
    page, _ = reporter.request("/report.php?message=1", 200)
    fields = {"csrf": Inputs(page).values["csrf"], "reason": "その他", "detail": "Audit report"}
    reporter.request("/report.php?message=1", 403, fields | {"csrf": "invalid"})
    page, _ = reporter.request("/report.php?message=1", 200, fields)
    require("通報を受け付けました" in page, "member report submission and ordinary-user access denial")

    require(admin.login("000000") == "/admin-auth.php", "admin password requires a second factor")
    admin.request("/admin.php", 404)
    page, _ = admin.request("/admin-auth.php", 200)
    auth = {"csrf": Inputs(page).values["csrf"]}
    page, _ = admin.request("/admin-auth.php", 200, auth | {"code": "invalid"})
    require("認証に失敗しました" in page, "invalid TOTP rejected")
    step = fresh_step()
    admin.request("/admin-auth.php", 303, auth | {"code": otp(step - 1)})
    page, _ = admin.request("/admin.php", 200)
    require(MESSAGE not in page, "admin landing page does not expose report text")
    evidence = {"csrf": Inputs(page).values["csrf"], "action": "voice_evidence_query", "mode": "report", "value": "1"}
    admin.request("/admin.php", 403, evidence | {"csrf": "invalid", "otp": otp(step)})
    page, _ = admin.request("/admin.php", 200, evidence | {"otp": otp(step - 1)})
    require(MESSAGE not in page and "認証に失敗しました" in page, "used TOTP cannot open evidence")
    page, _ = admin.request("/admin.php", 200, evidence | {"otp": otp(step)})
    require(MESSAGE in page, "fresh TOTP allows evidence viewing")

    page, _ = admin.request("/admin-warnings.php?report=1", 200)
    issue = {"csrf": Inputs(page).values["csrf"], "action": "issue", "report_id": "1", "severity": "1", "reason": WARNING}
    admin.request("/admin-warnings.php", 403, issue | {"csrf": "invalid"})
    admin.request("/admin-warnings.php", 303, issue)
    target.request("/rooms.php", 303)
    page, _ = target.request("/warning.php", 200)
    ids = Inputs(page).values
    require(WARNING in page and ids.get("warning_id") == "1", "issued warning applies only to the target")
    reporter.request("/rooms.php", 200)
    target.request("/warning.php", 303, {
        "csrf": ids["csrf"], "warning_id": "1", "acknowledge": "yes",
    })
    target.request("/rooms.php", 200)
    admin.request("/admin-warnings.php", 303, issue | {"action": "revoke", "warning_id": "1"})
    print("PASS warning acknowledgement and revocation", flush=True)


def main():
    image = docker("build", "--quiet", ".")
    container = docker("run", "--detach", "--publish", "127.0.0.1::80", image)
    try:
        binding = docker("port", container, "80/tcp")
        port = re.fullmatch(r"127\.0\.0\.1:(\d+)", binding)[1]
        origin = f"http://127.0.0.1:{port}"
        for _ in range(60):
            try:
                Client(origin).request("/", 200)
                break
            except (OSError, RuntimeError):
                time.sleep(0.25)
        else:
            raise RuntimeError("disposable container did not become ready")
        docker("exec", "-i", "-u", "www-data", container, "php", "-r", FIXTURE,
               data=json.dumps({"password": PASSWORD, "secret": SECRET.hex(), "message": MESSAGE}))
        check(origin)
        docker("exec", "-i", "-u", "www-data", container, "php", "-r", VERIFY, data=MESSAGE)
        print("PASS persisted encrypted report and warning state")
    finally:
        docker("rm", "--force", container)


if __name__ == "__main__":
    main()

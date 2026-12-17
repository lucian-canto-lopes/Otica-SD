#!/usr/bin/env python3
"""Teste de recuperação de senha usando API, MySQL, worker e Mailpit isolados."""
import concurrent.futures
import hashlib
import http.cookiejar
import json
import re
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

API = "http://127.0.0.1:18091/api/index.php"
MAILPIT = "http://127.0.0.1:18092/api/v1"
COMPOSE = [
    "docker", "compose", "-p", "ocular-recovery-local",
    "-f", "compose.yaml", "-f", "tests/compose.password-recovery.yaml",
]
OLD_PASSWORD = "SenhaLocalAntiga!35"
NEW_PASSWORD = "SenhaLocalNova!42"


class Client:
    def __init__(self):
        self.http = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.screen = uuid.uuid4().hex
        self.csrf = ""

    def request(self, action, payload=None, status=200, method=None):
        req = urllib.request.Request(
            API + "?" + urllib.parse.urlencode({"action": action}),
            data=json.dumps(payload).encode() if payload is not None else None,
            headers={"Content-Type": "application/json", "X-CSRF-Token": self.csrf, "X-Screen-Id": self.screen},
            method=method,
        )
        try:
            response = self.http.open(req, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            code = response.code
            data = json.loads(response.read())
        expected = status if isinstance(status, tuple) else (status,)
        assert code in expected, (action, code, expected, data.get("error"))
        return code, data

    def login(self, email, password):
        self.request("login", {"email": email, "password": password})
        _, me = self.request("me")
        self.csrf = me["csrf"]
        return me

    def select_company(self, company_id):
        self.request("select_company", {"company_id": company_id})


def php(code):
    result = subprocess.run(
        [*COMPOSE, "exec", "-T", "api", "php"],
        input='<?php require "/var/www/src/bootstrap.php";\n' + code,
        text=True, capture_output=True, check=True,
    )
    return json.loads(result.stdout)


def worker():
    subprocess.run([*COMPOSE, "exec", "-T", "api", "php", "/var/www/worker.php", "--once"],
                   capture_output=True, check=True)


def mail_json(endpoint):
    with urllib.request.urlopen(MAILPIT + endpoint, timeout=5) as response:
        return json.load(response)


def received_tokens(email):
    tokens = []
    for message in mail_json("/messages")["messages"]:
        if not any(recipient.get("Address") == email for recipient in message["To"]):
            continue
        detail = mail_json("/message/" + message["ID"])
        link = re.search(r"http://localhost:18091/#/redefinir-senha\?token=([0-9a-f]{64})", detail["Text"])
        assert link, "O e-mail deveria conter o link de recuperação configurado"
        tokens.append(link.group(1))
    return tokens


def seed():
    return php('''
$marker = bin2hex(random_bytes(5));
$email = "owner-" . $marker . "@example.test";
$adminEmail = "admin-" . $marker . "@example.test";
$hash = password_hash("SenhaLocalAntiga!35", PASSWORD_DEFAULT);
$user = insertRow("users", ["name"=>"Proprietário teste", "email"=>$email, "password_hash"=>$hash]);
$admin = insertRow("users", ["name"=>"Administrador teste", "email"=>$adminEmail, "password_hash"=>$hash, "is_superadmin"=>1]);
$plan = fetchValue("SELECT id FROM plans ORDER BY id LIMIT 1");
$companies = [];
foreach ([1, 2] as $number) {
    $companyId = insertRow("companies", ["name"=>"Ótica teste " . $marker . " / " . $number, "status"=>"active", "plan_id"=>$plan]);
    insertRow("company_users", ["company_id"=>$companyId, "user_id"=>$user, "role"=>"owner"]);
    $companies[] = $companyId;
}
echo json_encode(["user"=>$user, "admin"=>$admin, "email"=>$email, "admin_email"=>$adminEmail, "companies"=>$companies]);
''')


def reset_payload(token, password=NEW_PASSWORD):
    return {"token": token, "password": password, "password_confirmation": password}


def main():
    for _ in range(40):
        try:
            Client().request("health")
            break
        except (OSError, ValueError):
            time.sleep(0.5)
    else:
        raise RuntimeError("A API local de teste não respondeu.")

    # Cada execução em um banco descartável começa com os próprios limites de tentativas.
    php('executeQuery("DELETE FROM password_reset_rate_limits"); echo json_encode(true);')
    fixture = seed()
    user_id = int(fixture["user"])
    email = fixture["email"]
    first, second, admin, anonymous = Client(), Client(), Client(), Client()
    first.login(email, OLD_PASSWORD)
    second.login(email, OLD_PASSWORD)
    for client, company_id in zip((first, second), fixture["companies"]):
        client.select_company(company_id)
    admin.login(fixture["admin_email"], OLD_PASSWORD)

    unknown = "unknown-" + uuid.uuid4().hex + "@example.test"
    request = {"email": email}
    _, known_response = anonymous.request("forgot_password", request, 202)
    _, unknown_response = anonymous.request("forgot_password", {"email": unknown}, 202)
    assert known_response == unknown_response, "Resposta revelou a existência da conta"
    assert received_tokens(email) == [], "A API deveria apenas enfileirar o e-mail"
    for _ in range(3):
        anonymous.request("forgot_password", request, 202)
    worker()
    tokens = received_tokens(email)
    assert len(tokens) == len(set(tokens)) == 3, "Limite não respeitado ou e-mail ausente"
    assert received_tokens(unknown) == [], "Conta inexistente não deve receber e-mail"

    saved = php(f'echo json_encode(fetchAllRows("SELECT token_hash, selector, mail_status FROM password_resets WHERE user_id = ?", [{user_id}]));')
    assert {row["token_hash"] for row in saved} == {hashlib.sha256(token.encode()).hexdigest() for token in tokens}
    assert all(row["mail_status"] == "sent" and row["selector"] not in tokens for row in saved)

    expired_hash = hashlib.sha256(tokens[2].encode()).hexdigest()
    php(f'executeQuery("UPDATE password_resets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?", ["{expired_hash}"]); echo json_encode(true);')
    anonymous.request("reset_password", reset_payload(tokens[2]), 422)
    anonymous.request("reset_password", {**reset_payload(tokens[0]), "password_confirmation": "outraSenha"}, 422)

    # Duas confirmações simultâneas do mesmo token: apenas uma deve ser aceita.
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as executor:
        results = list(executor.map(lambda _: Client().request("reset_password", reset_payload(tokens[0]), (200, 422))[0], range(2)))
    assert sorted(results) == [200, 422], "O token foi consumido mais de uma vez"
    anonymous.request("reset_password", reset_payload(tokens[1]), 422)
    anonymous.request("reset_password", reset_payload(tokens[0]), 422)
    for client in (first, second):
        _, result = client.request("me", status=401)
        assert result["code"] == "session_revoked"
    active = php(f'echo json_encode((int) fetchValue("SELECT COUNT(*) FROM user_sessions WHERE user_id = ?", [{user_id}]));')
    assert active == 0
    anonymous.request("login", {"email": email, "password": OLD_PASSWORD}, 401)
    new_session = Client()
    new_session.login(email, NEW_PASSWORD)
    admin.request("me")  # A redefinição do proprietário não afeta outra conta.

    # O administrador global não depende da tabela de telas para ter as sessões revogadas.
    anonymous.request("forgot_password", {"email": fixture["admin_email"]}, 202)
    worker()
    admin_tokens = received_tokens(fixture["admin_email"])
    assert len(admin_tokens) == 1
    anonymous.request("reset_password", reset_payload(admin_tokens[0]), 200)
    admin.request("me", status=401)
    admin = Client()
    admin.login(fixture["admin_email"], NEW_PASSWORD)
    anonymous.request("forgot_password", {"email": fixture["admin_email"]}, 202)
    worker()
    stale_tokens = set(received_tokens(fixture["admin_email"])) - set(admin_tokens)
    assert len(stale_tokens) == 1
    profile_password = "SenhaOutraSessao!62"
    admin.request("profile", {"name": "Administrador teste", "current_password": NEW_PASSWORD,
                              "new_password": profile_password}, method="PATCH")
    anonymous.request("reset_password", reset_payload(stale_tokens.pop()), 422)
    Client().login(fixture["admin_email"], profile_password)
    print("OK: SMTP local, respostas uniformes, limite, token em hash, expiração, concorrência, sessão multi-ótica, administrador global e login com a nova senha.")


if __name__ == "__main__":
    main()

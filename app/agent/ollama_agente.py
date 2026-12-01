#!/usr/bin/env python3
"""
Agente que liga este computador (com Ollama) ao backoffice do site.

Este ficheiro é o LANÇADOR: emparelha o computador, vai buscar ao site o núcleo do agente (agente_core.py),
mantém-no atualizado e corre-o. Quando o site tem uma versão nova (basta publicar os ficheiros em app/agent/),
o agente acaba os pedidos em curso, descarrega os ficheiros que mudaram e volta a arrancar sozinho —
incluindo este, se também tiver mudado. Não é preciso ir ao computador.

Cada ficheiro descarregado tem de ter a impressão digital (SHA-256) que o site anuncia e de compilar sem erros;
se a versão nova não arrancar, volta à anterior. Para desligar as atualizações: --sem-atualizar.

Só usa a biblioteca padrão do Python (3.9+): não é preciso instalar nada.

Primeira vez (código criado no backoffice, em "Computadores IA"):
    python ollama_agente.py --site https://fbnsantos.com --codigo ABCD-1234
Depois:
    python ollama_agente.py
Arrancar sozinho ao entrar no Windows:
    python ollama_agente.py --instalar
"""
import argparse
import hashlib
import json
import os
import platform
import shutil
import ssl
import subprocess
import sys
import time
import types
import urllib.error
import urllib.request
from pathlib import Path

LAUNCHER_VERSION = "2.0"
CONFIG = Path.home() / ".ollama_agente.json"
CODE_DIR = Path.home() / ".ollama_agente"  # onde fica o núcleo descarregado do site
LAUNCHER = Path(__file__).resolve()
UA = f"fbn-ollama-agent/{LAUNCHER_VERSION} (Python {platform.python_version()})"


def log(*a):
    print(time.strftime("%H:%M:%S"), *a, flush=True)


def ssl_context():
    """
    Contexto HTTPS que verifica sempre o certificado do site. O Python instalado a partir de python.org no macOS
    não traz certificados de raiz (é preciso correr "Install Certificates.command"); nesse caso usa-se o certifi,
    se existir, ou as autoridades de raiz do próprio macOS.
    """
    ctx = ssl.create_default_context()
    if ctx.cert_store_stats().get("x509_ca", 0):
        return ctx
    try:
        import certifi
        return ssl.create_default_context(cafile=certifi.where())
    except ImportError:
        pass
    if sys.platform == "darwin":
        try:
            pem = subprocess.check_output(["security", "find-certificate", "-a", "-p",
                                           "/System/Library/Keychains/SystemRootCertificates.keychain"],
                                          text=True, timeout=20)
            ctx.load_verify_locations(cadata=pem)
        except Exception:
            pass
    return ctx


SSL_CTX = None


class HttpError(Exception):
    def __init__(self, status, message):
        super().__init__(f"HTTP {status}: {message}")
        self.status = status


def http(method, url, data=None, token=None, timeout=60, raw=False):
    body = json.dumps(data).encode() if data is not None else None
    req = urllib.request.Request(url, data=body, method=method)
    req.add_header("User-Agent", UA)
    req.add_header("Accept", "*/*" if raw else "application/json")
    if body is not None:
        req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", f"Bearer {token}")
    global SSL_CTX
    ctx = None
    if url.startswith("https://"):
        SSL_CTX = SSL_CTX or ssl_context()
        ctx = SSL_CTX
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as r:
            content = r.read()
            if raw:
                return content
            return json.loads(content) if content else {}
    except urllib.error.HTTPError as e:
        try:
            msg = json.loads(e.read()).get("error", {}).get("message", "")
        except Exception:
            msg = e.reason
        raise HttpError(e.code, msg) from None


# ---------- Atualizações ----------

def sha256(data):
    return hashlib.sha256(data).hexdigest()


def targets():
    """Os únicos ficheiros que o site pode atualizar, e onde ficam. Nomes vindos do site fora desta lista são ignorados."""
    return {"ollama_agente.py": LAUNCHER, "agente_core.py": CODE_DIR / "agente_core.py"}


def sync(cfg):
    """
    Descarrega do site os ficheiros do agente que mudaram. Devolve (versão, o lançador mudou?).
    Cada ficheiro tem de bater certo com a impressão digital anunciada e de compilar antes de substituir o antigo,
    que fica guardado como .bak.
    """
    manifest = http("GET", cfg["site"] + "/api/nodes/agent", token=cfg["token"], timeout=30)
    if manifest.get("version") == cfg.get("agent_bad") and targets()["agente_core.py"].exists():
        return cfg.get("agent_version", ""), False  # esta versão já falhou aqui: fica a que funciona
    launcher_changed = False
    for name, target in targets().items():
        want = (manifest.get("files") or {}).get(name)
        if not want or (target.exists() and sha256(target.read_bytes()) == want):
            continue
        data = http("GET", f"{cfg['site']}/api/nodes/agent/{name}", token=cfg["token"], timeout=60, raw=True)
        if sha256(data) != want:
            raise RuntimeError(f"{name}: o ficheiro recebido não bate certo com a impressão digital anunciada.")
        compile(data, name, "exec")  # SyntaxError aqui: fica a versão antiga
        target.parent.mkdir(parents=True, exist_ok=True)
        if target.exists():
            shutil.copy2(target, target.with_name(target.name + ".bak"))
        tmp = target.with_name(target.name + ".novo")
        tmp.write_bytes(data)
        os.replace(tmp, target)
        log(f"Atualizado: {name} ({target})")
        launcher_changed |= target == LAUNCHER
    return manifest["version"], launcher_changed


def update_failed(cfg, e):
    """Guarda o motivo (aparece no backoffice) e espera 10 min antes de tentar sozinho outra vez."""
    log("Não foi possível atualizar o agente:", e)
    cfg["update_error"] = f"{e}"[:300] or type(e).__name__
    cfg["update_retry_after"] = time.time() + 600
    save_config(cfg)


def restore_backup(name):
    target = targets()[name]
    bak = target.with_name(target.name + ".bak")
    if bak.exists():
        os.replace(bak, target)
        return True
    return False


def load_core():
    # Sempre um módulo novo, lido do ficheiro (sem a cache .pyc, que podia ficar com a versão anterior).
    path = targets()["agente_core.py"]
    module = types.ModuleType("agente_core")
    module.__file__ = str(path)
    exec(compile(path.read_bytes(), str(path), "exec"), module.__dict__)
    return module


def restart(log_file):
    """Volta a arrancar o lançador (só quando ele próprio mudou)."""
    args = [sys.executable, str(LAUNCHER)] + (["--log", log_file] if log_file else [])
    log("O lançador mudou: a reiniciar…")
    sys.stdout.flush()
    if sys.platform == "win32":
        subprocess.Popen(args, close_fds=True)  # os.execv no Windows não lida bem com espaços nos caminhos
        os._exit(0)
    os.execv(sys.executable, args)


# ---------- Arranque ----------

def load_config():
    try:
        return json.loads(CONFIG.read_text(encoding="utf-8"))
    except Exception:
        return {}


def save_config(cfg):
    CONFIG.write_text(json.dumps(cfg, indent=2), encoding="utf-8")
    try:
        os.chmod(CONFIG, 0o600)
    except Exception:
        pass


def install_windows_startup():
    if sys.platform != "win32":
        print("Em Linux use um serviço systemd ou o crontab (@reboot); em macOS um LaunchAgent.")
        return
    pythonw = Path(sys.executable).with_name("pythonw.exe")
    exe = pythonw if pythonw.exists() else Path(sys.executable)
    startup = Path(os.environ["APPDATA"]) / "Microsoft/Windows/Start Menu/Programs/Startup/ollama_agente.cmd"
    log_file = CONFIG.with_suffix(".log")
    startup.write_text(f'@echo off\r\nstart "" "{exe}" "{LAUNCHER}" --log "{log_file}"\r\n', encoding="utf-8")
    print(f"Pronto: o agente arranca ao entrar no Windows ({startup}).\nRegisto em {log_file}")


def token_ok(cfg):
    """A chave guardada ainda é aceite por este site? (Sem ligação conta como não: tenta-se emparelhar.)"""
    try:
        http("GET", cfg["site"] + "/api/nodes/agent", token=cfg["token"], timeout=20)
        return True
    except HttpError as e:
        return e.status not in (401, 403)  # o site valida a chave antes de tudo: outro erro quer dizer que a aceitou
    except Exception:
        return False


def pair(cfg, code):
    info = {"hostname": platform.node(), "os": f"{platform.system()} {platform.release()}",
            "agent": LAUNCHER_VERSION, "python": platform.python_version()}
    try:
        r = http("POST", cfg["site"] + "/api/nodes/pair", {"code": code, "info": info})
    except HttpError as e:
        sys.exit(f"Não foi possível emparelhar: {e}")
    except (urllib.error.URLError, OSError) as e:
        reason = getattr(e, "reason", e)
        hint = ""
        if isinstance(reason, ssl.SSLCertVerificationError):
            hint = ("\nO Python não encontrou os certificados de raiz. No macOS, abra a pasta Aplicações → Python 3.x"
                    " e corra «Install Certificates.command», ou instale-os com: python3 -m pip install certifi")
        sys.exit(f"Sem ligação a {cfg['site']}: {reason}{hint}")
    cfg["token"] = r["token"]
    save_config(cfg)
    log(f"Emparelhado como «{r['node']['name']}». Chave guardada em {CONFIG}")


def main():
    p = argparse.ArgumentParser(description="Liga este computador (Ollama) ao backoffice do site.")
    p.add_argument("--site", help="endereço do site, ex.: https://fbnsantos.com")
    p.add_argument("--codigo", help="código de emparelhamento criado no backoffice")
    p.add_argument("--ollama", default=None, help="endereço do Ollama (por omissão http://127.0.0.1:11434)")
    p.add_argument("--max-pedidos", type=int, default=None, help="pedidos em simultâneo (por omissão 1)")
    p.add_argument("--modelos", default=None, help="só disponibilizar estes modelos, separados por vírgulas")
    p.add_argument("--instalar", action="store_true", help="arrancar sozinho ao entrar no Windows")
    p.add_argument("--sem-atualizar", action="store_true", help="não atualizar o agente a partir do site (fica guardado)")
    p.add_argument("--atualizar", action="store_true", help="voltar a ligar as atualizações a partir do site")
    p.add_argument("--log", help=argparse.SUPPRESS)
    a = p.parse_args()

    if a.log:
        sys.stdout = sys.stderr = open(a.log, "a", encoding="utf-8", buffering=1)
    if a.instalar:
        install_windows_startup()
        return

    cfg = load_config()
    for key, val in (("site", a.site), ("ollama", a.ollama), ("max_jobs", a.max_pedidos), ("models", a.modelos)):
        if val is not None:
            cfg[key] = val
    if a.sem_atualizar or a.atualizar:
        cfg["auto_update"] = bool(a.atualizar)
    cfg.setdefault("ollama", "http://127.0.0.1:11434")
    cfg.setdefault("max_jobs", 1)
    cfg.setdefault("auto_update", True)
    if not cfg.get("site"):
        p.error("indique --site https://… (só da primeira vez)")
    cfg["site"] = cfg["site"].rstrip("/")
    if not cfg["site"].startswith("https://") and "localhost" not in cfg["site"] and "127.0.0.1" not in cfg["site"]:
        p.error("o site tem de usar https://")

    if a.codigo:
        # O código só serve uma vez. Se este computador já tem uma chave válida para o site, usa-a e ignora o código
        # (assim pode repetir o mesmo comando, por exemplo depois de descarregar o agente de novo).
        if cfg.get("token") and token_ok(cfg):
            log(f"Este computador já está emparelhado com {cfg['site']}: uso a chave guardada em {CONFIG}"
                " (o código não é preciso; da próxima vez basta correr sem --codigo).")
        else:
            pair(cfg, a.codigo)
    elif not cfg.get("token"):
        p.error("da primeira vez indique --codigo (criado no backoffice, em Computadores IA)")
    save_config(cfg)

    core_path = targets()["agente_core.py"]
    forced = False
    while True:
        # 1. Ficheiros do site (sempre da primeira vez; depois só se as atualizações estiverem ligadas).
        if cfg["auto_update"] or not core_path.exists():
            if forced:
                cfg.pop("agent_bad", None)  # pedido no backoffice: volta a experimentar mesmo uma versão que falhou
            try:
                version, launcher_changed = sync(cfg)
                if version != cfg.get("agent_version"):
                    cfg["agent_prev"], cfg["agent_version"] = cfg.get("agent_version", ""), version
                for k in ("update_error", "update_retry_after"):
                    cfg.pop(k, None)
                save_config(cfg)
                if launcher_changed:
                    restart(a.log)
            except HttpError as e:
                if e.status in (401, 403):
                    sys.exit(f"O site recusou a chave: {e}\nGere um código novo no backoffice e corra com --codigo.")
                update_failed(cfg, e)
            except Exception as e:
                update_failed(cfg, e)
            if not core_path.exists():
                log("Ainda não há núcleo do agente neste computador; nova tentativa em 30 s.")
                time.sleep(30)
                continue

        # 2. Correr o núcleo. Se uma versão nova rebentar, volta à anterior e não insiste nessa versão.
        version = cfg.get("agent_version", "")
        try:
            result = load_core().run(sys.modules[__name__], cfg, version)
        except KeyboardInterrupt:
            log("Parado.")
            return
        except SystemExit:
            raise
        except Exception as e:
            log("O agente falhou:", repr(e))
            if version and restore_backup("agente_core.py"):
                log(f"Voltei à versão anterior; a versão {version} do site fica de lado até haver outra.")
                cfg["agent_bad"], cfg["agent_version"] = version, cfg.get("agent_prev", "")
                cfg["update_error"] = f"A versão {version} falhou ao arrancar ({e!r:.200}); voltou à anterior."
                save_config(cfg)
            time.sleep(10)
            continue
        if result not in ("update", "update!"):
            return
        forced = result == "update!"
        log("A atualizar o agente…")

if __name__ == "__main__":
    main()

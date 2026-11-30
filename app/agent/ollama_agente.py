#!/usr/bin/env python3
"""
Agente que liga este computador (com Ollama) ao backoffice do site.

O agente liga ELE ao site por HTTPS: dá sinal de vida com os modelos instalados, pergunta se há pedidos,
corre-os no Ollama local e devolve a resposta aos bocados. O Ollama continua só em 127.0.0.1 — nunca fica
exposto à internet — e o agente só aceita conversar, gerar texto e calcular embeddings
(nunca instala nem apaga modelos por ordem do site).

Só usa a biblioteca padrão do Python (3.9+): não é preciso instalar nada.

Primeira vez (código criado no backoffice, em "Computadores IA"):
    python ollama_agente.py --site https://fbnsantos.com --codigo ABCD-1234
Depois:
    python ollama_agente.py
Arrancar sozinho ao entrar no Windows:
    python ollama_agente.py --instalar
"""
import argparse
import json
import os
import platform
import socket
import ssl
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
from pathlib import Path

VERSION = "1.0"
CONFIG = Path.home() / ".ollama_agente.json"
UA = f"fbn-ollama-agent/{VERSION} (Python {platform.python_version()})"
HEARTBEAT_EVERY = 30
SEND_EVERY = 0.7  # segundos entre envios de bocados da resposta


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


def http(method, url, data=None, token=None, timeout=60):
    body = json.dumps(data).encode() if data is not None else None
    req = urllib.request.Request(url, data=body, method=method)
    req.add_header("User-Agent", UA)
    req.add_header("Accept", "application/json")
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
            raw = r.read()
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as e:
        try:
            msg = json.loads(e.read()).get("error", {}).get("message", "")
        except Exception:
            msg = e.reason
        raise HttpError(e.code, msg) from None


# ---------- Informação do computador ----------

def ram_gb():
    try:
        if sys.platform == "win32":
            import ctypes

            class MS(ctypes.Structure):
                _fields_ = [("l", ctypes.c_ulong), ("load", ctypes.c_ulong), ("total", ctypes.c_ulonglong),
                            ("avail", ctypes.c_ulonglong), ("tp", ctypes.c_ulonglong), ("ap", ctypes.c_ulonglong),
                            ("tv", ctypes.c_ulonglong), ("av", ctypes.c_ulonglong), ("ae", ctypes.c_ulonglong)]
            m = MS()
            m.l = ctypes.sizeof(MS)
            ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(m))
            return round(m.total / 1024 ** 3)
        if sys.platform == "darwin":
            return round(int(subprocess.check_output(["sysctl", "-n", "hw.memsize"])) / 1024 ** 3)
        return round(os.sysconf("SC_PAGE_SIZE") * os.sysconf("SC_PHYS_PAGES") / 1024 ** 3)
    except Exception:
        return None


def gpu():
    try:
        out = subprocess.check_output(["nvidia-smi", "--query-gpu=name,memory.total", "--format=csv,noheader"],
                                      timeout=5, stderr=subprocess.DEVNULL, text=True)
        return "; ".join(line.strip() for line in out.splitlines() if line.strip())
    except Exception:
        return "Apple Silicon" if sys.platform == "darwin" and platform.machine() == "arm64" else ""


def machine_info(ollama):
    try:
        ollama_version = http("GET", f"{ollama}/api/version", timeout=5).get("version", "")
    except Exception:
        ollama_version = ""
    return {
        "hostname": socket.gethostname(),
        "os": f"{platform.system()} {platform.release()}",
        "cpu": f"{platform.machine()} · {os.cpu_count()} núcleos",
        "ram_gb": ram_gb(),
        "gpu": gpu(),
        "ollama": ollama_version,
        "agent": VERSION,
        "python": platform.python_version(),
    }


# ---------- Agente ----------

class Agent:
    def __init__(self, site, token, ollama, max_jobs, allow):
        self.site = site.rstrip("/")
        self.token = token
        self.ollama = ollama.rstrip("/")
        self.max_jobs = max_jobs
        self.allow = allow  # lista de modelos permitidos (vazia = todos)
        self.busy = 0
        self.lock = threading.Lock()
        self.info = machine_info(self.ollama)
        self.last_heartbeat = 0

    def api(self, method, path, data=None, timeout=60):
        return http(method, self.site + "/api/nodes" + path, data, self.token, timeout)

    def models(self):
        tags = http("GET", f"{self.ollama}/api/tags", timeout=10).get("models", [])
        try:
            loaded = http("GET", f"{self.ollama}/api/ps", timeout=10).get("models", [])
        except Exception:
            loaded = []
        keep = lambda m: not self.allow or m.get("name") in self.allow or m.get("name", "").split(":")[0] in self.allow
        slim = lambda m: {"name": m.get("name"), "size": m.get("size", 0), "details": m.get("details", {})}
        return [slim(m) for m in tags if keep(m)], [slim(m) for m in loaded if keep(m)]

    def heartbeat(self):
        try:
            models, loaded = self.models()
        except Exception as e:
            log("Ollama não responde em", self.ollama, "—", e)
            models, loaded = [], []
        r = self.api("POST", "/heartbeat", {"info": self.info, "models": models, "loaded": loaded, "max_jobs": self.max_jobs})
        self.last_heartbeat = time.time()
        return r, models

    def run(self):
        r, models = self.heartbeat()
        log(f"Ligado a {self.site} como «{r.get('name')}» com {len(models)} modelo(s):",
            ", ".join(m["name"] for m in models) or "(nenhum — instale um com: ollama pull llama3.2)")
        backoff = 2
        while True:
            try:
                if time.time() - self.last_heartbeat > HEARTBEAT_EVERY:
                    self.heartbeat()
                if self.busy >= self.max_jobs:
                    time.sleep(0.5)
                    continue
                job = self.api("GET", "/jobs/next?wait=20", timeout=60).get("job")
                backoff = 2
                if job:
                    with self.lock:
                        self.busy += 1
                    threading.Thread(target=self.do_job, args=(job,), daemon=True).start()
            except HttpError as e:
                if e.status in (401, 403):
                    log("O site recusou a chave:", e, "\nGere um código novo no backoffice e corra com --codigo.")
                    sys.exit(1)
                log("Erro do site:", e)
                time.sleep(backoff)
                backoff = min(backoff * 2, 60)
            except (urllib.error.URLError, TimeoutError, OSError) as e:
                log("Sem ligação ao site:", e, f"— nova tentativa em {backoff} s")
                time.sleep(backoff)
                backoff = min(backoff * 2, 60)

    # --- um pedido ---

    def report(self, uid, data):
        """Envia ao site; devolve False se o pedido foi cancelado."""
        for attempt in range(5):
            try:
                return not self.api("POST", f"/jobs/{uid}", data, timeout=30).get("cancelled")
            except HttpError as e:
                if e.status == 404:
                    return False
                time.sleep(2 * (attempt + 1))
            except (urllib.error.URLError, TimeoutError, OSError):
                time.sleep(2 * (attempt + 1))
        return False

    def do_job(self, job):
        uid, kind, model, req = job["id"], job["kind"], job["model"], job.get("request", {})
        log(f"Pedido {uid[:8]} · {kind} · {model}")
        started = time.time()
        try:
            if self.allow and model not in self.allow and model.split(":")[0] not in self.allow:
                raise RuntimeError("Modelo não permitido neste computador.")
            if kind == "embed":
                r = http("POST", f"{self.ollama}/api/embed", {"model": model, "input": req.get("input", [])}, timeout=600)
                self.report(uid, {"done": True, "result": {"embeddings": r.get("embeddings", [])},
                                  "prompt_tokens": r.get("prompt_eval_count", 0)})
            else:
                self.stream(uid, kind, model, req)
            log(f"Pedido {uid[:8]} concluído em {time.time() - started:.1f} s")
        except Exception as e:
            log(f"Pedido {uid[:8]} falhou:", e)
            self.report(uid, {"done": True, "error": str(e)[:500] or "Erro no computador."})
        finally:
            with self.lock:
                self.busy -= 1

    def stream(self, uid, kind, model, req):
        if kind == "chat":
            url, body = "/api/chat", {"model": model, "messages": req.get("messages", [])}
        else:
            url, body = "/api/generate", {"model": model, "prompt": req.get("prompt", "")}
            if req.get("system"):
                body["system"] = req["system"]
        body["stream"] = True
        if req.get("options"):
            body["options"] = req["options"]
        if req.get("format"):
            body["format"] = req["format"]
        http_req = urllib.request.Request(self.ollama + url, data=json.dumps(body).encode(), method="POST",
                                          headers={"Content-Type": "application/json"})
        buf, last_send, final = "", time.time(), {}
        with urllib.request.urlopen(http_req, timeout=900) as r:
            for line in r:
                if not line.strip():
                    continue
                part = json.loads(line)
                if part.get("error"):
                    raise RuntimeError(part["error"])
                buf += (part.get("message") or {}).get("content", "") if kind == "chat" else part.get("response", "")
                if part.get("done"):
                    final = part
                    break
                if buf and time.time() - last_send >= SEND_EVERY:
                    if not self.report(uid, {"append": buf}):
                        log(f"Pedido {uid[:8]} cancelado no site.")
                        return
                    buf, last_send = "", time.time()
        self.report(uid, {"append": buf, "done": True,
                          "prompt_tokens": final.get("prompt_eval_count", 0),
                          "completion_tokens": final.get("eval_count", 0)})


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
    startup.write_text(f'@echo off\r\nstart "" "{exe}" "{Path(__file__).resolve()}" --log "{log_file}"\r\n', encoding="utf-8")
    print(f"Pronto: o agente arranca ao entrar no Windows ({startup}).\nRegisto em {log_file}")


def main():
    p = argparse.ArgumentParser(description="Liga este computador (Ollama) ao backoffice do site.")
    p.add_argument("--site", help="endereço do site, ex.: https://fbnsantos.com")
    p.add_argument("--codigo", help="código de emparelhamento criado no backoffice")
    p.add_argument("--ollama", default=None, help="endereço do Ollama (por omissão http://127.0.0.1:11434)")
    p.add_argument("--max-pedidos", type=int, default=None, help="pedidos em simultâneo (por omissão 1)")
    p.add_argument("--modelos", default=None, help="só disponibilizar estes modelos, separados por vírgulas")
    p.add_argument("--instalar", action="store_true", help="arrancar sozinho ao entrar no Windows")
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
    cfg.setdefault("ollama", "http://127.0.0.1:11434")
    cfg.setdefault("max_jobs", 1)
    if not cfg.get("site"):
        p.error("indique --site https://… (só da primeira vez)")
    cfg["site"] = cfg["site"].rstrip("/")
    if not cfg["site"].startswith("https://") and "localhost" not in cfg["site"] and "127.0.0.1" not in cfg["site"]:
        p.error("o site tem de usar https://")

    if a.codigo:
        info = machine_info(cfg["ollama"])
        try:
            r = http("POST", cfg["site"] + "/api/nodes/pair", {"code": a.codigo, "info": info})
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
    elif not cfg.get("token"):
        p.error("da primeira vez indique --codigo (criado no backoffice, em Computadores IA)")
    else:
        save_config(cfg)

    allow = [m.strip() for m in str(cfg.get("models") or "").split(",") if m.strip()]
    agent = Agent(cfg["site"], cfg["token"], cfg["ollama"], max(1, int(cfg["max_jobs"])), allow)
    try:
        agent.run()
    except KeyboardInterrupt:
        log("Parado.")


if __name__ == "__main__":
    main()

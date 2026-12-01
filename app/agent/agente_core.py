"""
Núcleo do agente Ollama: dá sinal de vida ao site, vai buscar pedidos, corre-os no Ollama local e devolve a resposta.

Este ficheiro NÃO se corre diretamente: é o ollama_agente.py (o lançador) que o descarrega do site, o mantém
atualizado e o carrega. Quando o site tem uma versão nova, o núcleo acaba os pedidos em curso, deixa de aceitar
novos e devolve "update" ao lançador, que descarrega os ficheiros novos e volta a arrancar — sem ir ao computador.

O Ollama continua só em 127.0.0.1 e o agente só aceita conversar, gerar texto e calcular embeddings
(nunca instala nem apaga modelos por ordem do site).
"""
import json
import os
import platform
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request

HEARTBEAT_EVERY = 30  # por omissão; o site pode pedir outro (Computadores IA → Sinal de vida)
POLL_WAIT = 20  # espera máxima por pedido novo em cada pergunta ao site
SEND_EVERY = 0.7  # segundos entre envios de bocados da resposta
ALIVE_EVERY = 20  # enquanto o modelo carrega ou pensa em silêncio, avisa o site de que o pedido continua vivo
KEEP_LOADED = "30m"  # o Ollama descarrega o modelo ao fim de 5 min sem uso; recarregar demora

# Vêm do lançador (ver run): pedidos HTTP com o certificado certo, erros HTTP e registo.
http = HttpError = log = None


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


def machine_info(ollama, version):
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
        "agent": version,
        "python": platform.python_version(),
    }


# ---------- Agente ----------

class Agent:
    def __init__(self, site, token, ollama, max_jobs, allow, version, auto_update, skip_version,
                 update_error="", retry_after=0):
        self.site = site.rstrip("/")
        self.token = token
        self.ollama = ollama.rstrip("/")
        self.max_jobs = max_jobs
        self.allow = allow  # lista de modelos permitidos (vazia = todos)
        self.version = version
        self.auto_update = auto_update
        self.skip_version = skip_version  # versão que já falhou ao arrancar: não insistir
        self.update_to = None
        self.forced = False
        self.retry_after = retry_after  # a última atualização falhou: só volta a tentar sozinho depois disto
        self.busy = 0
        self.lock = threading.Lock()
        self.info = machine_info(self.ollama, version)
        self.info["update_error"] = update_error  # aparece no backoffice
        self.last_heartbeat = 0
        self.heartbeat_every = HEARTBEAT_EVERY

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
        try:
            every = max(5, min(300, int(r.get("heartbeat_every") or HEARTBEAT_EVERY)))
        except (TypeError, ValueError):
            every = HEARTBEAT_EVERY
        if every != self.heartbeat_every:
            log(f"Sinal de vida a cada {every} s (definido no backoffice).")
            self.heartbeat_every = every
        site_version = r.get("agent_version")
        if r.get("update_now") and not self.auto_update:
            log("O backoffice pediu para atualizar, mas as atualizações estão desligadas neste computador (--atualizar liga-as).")
        elif r.get("update_now") and site_version:
            # Pedido explícito do backoffice: atualiza já, mesmo que esta versão tenha falhado antes.
            self.update_to, self.forced = site_version, True
            log(f"O backoffice pediu para atualizar o agente ({site_version}); atualiza assim que acabar os pedidos em curso.")
        elif (self.auto_update and site_version and site_version != self.version and site_version != self.skip_version
              and not self.update_to and time.time() >= self.retry_after):
            self.update_to = site_version
            log(f"Há uma versão nova do agente no site ({site_version}); atualiza assim que acabar os pedidos em curso.")
        return r, models

    def run(self):
        r, models = self.heartbeat()
        log(f"Ligado a {self.site} como «{r.get('name')}» (agente {self.version}) com {len(models)} modelo(s):",
            ", ".join(m["name"] for m in models) or "(nenhum — instale um com: ollama pull llama3.2)")
        backoff = 2
        while True:
            try:
                if time.time() - self.last_heartbeat >= self.heartbeat_every:
                    self.heartbeat()
                if self.update_to:
                    # Não aceita pedidos novos; quando os atuais acabarem, o lançador atualiza e volta a arrancar.
                    if self.busy == 0:
                        return "update!" if self.forced else "update"
                    time.sleep(0.5)
                    continue
                if self.busy >= self.max_jobs:
                    time.sleep(0.5)
                    continue
                # A espera por pedidos não passa do intervalo do sinal de vida, para este não se atrasar.
                wait = max(1, min(POLL_WAIT, int(self.heartbeat_every - (time.time() - self.last_heartbeat))))
                job = self.api("GET", f"/jobs/next?wait={wait}", timeout=60).get("job")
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
        body["keep_alive"] = req.get("keep_alive") or KEEP_LOADED
        if "think" in req:
            body["think"] = req["think"]
        if req.get("options"):
            body["options"] = req["options"]
        if req.get("format"):
            body["format"] = req["format"]
        http_req = urllib.request.Request(self.ollama + url, data=json.dumps(body).encode(), method="POST",
                                          headers={"Content-Type": "application/json"})
        # Enquanto o Ollama carrega o modelo não chega nada; um sinal periódico impede o site de dar o pedido por perdido.
        stop, cancelled = threading.Event(), threading.Event()

        def alive():
            while not stop.wait(ALIVE_EVERY):
                if not self.report(uid, {}):
                    cancelled.set()
                    return

        threading.Thread(target=alive, daemon=True).start()
        buf, tbuf, last_send, final = "", "", time.time(), {}
        try:
            with urllib.request.urlopen(http_req, timeout=900) as r:
                for line in r:
                    if cancelled.is_set():
                        log(f"Pedido {uid[:8]} cancelado no site.")
                        return
                    if not line.strip():
                        continue
                    part = json.loads(line)
                    if part.get("error"):
                        raise RuntimeError(part["error"])
                    # Modelos que pensam (qwen3, deepseek-r1, gpt-oss…) mandam o raciocínio à parte, em «thinking».
                    src = (part.get("message") or {}) if kind == "chat" else part
                    buf += src.get("content" if kind == "chat" else "response", "") or ""
                    tbuf += src.get("thinking", "") or ""
                    if part.get("done"):
                        final = part
                        break
                    if (buf or tbuf) and time.time() - last_send >= SEND_EVERY:
                        if not self.report(uid, {"append": buf, "think": tbuf}):
                            log(f"Pedido {uid[:8]} cancelado no site.")
                            return
                        buf, tbuf, last_send = "", "", time.time()
        finally:
            stop.set()
        self.report(uid, {"append": buf, "think": tbuf, "done": True,
                          "prompt_tokens": final.get("prompt_eval_count", 0),
                          "completion_tokens": final.get("eval_count", 0)})


# ---------- Entrada (chamada pelo lançador) ----------

def run(launcher, cfg, version):
    """Corre até ser parado; devolve "update" (ou "update!", se pedido no backoffice) quando há uma versão nova
    no site e já não há pedidos em curso."""
    global http, HttpError, log
    http, HttpError, log = launcher.http, launcher.HttpError, launcher.log
    allow = [m.strip() for m in str(cfg.get("models") or "").split(",") if m.strip()]
    agent = Agent(cfg["site"], cfg["token"], cfg["ollama"], max(1, int(cfg["max_jobs"])), allow, version,
                  cfg.get("auto_update", True), cfg.get("agent_bad"), cfg.get("update_error", ""),
                  cfg.get("update_retry_after", 0))
    return agent.run()

import os, json, base64, logging, asyncio
from datetime import datetime
from zoneinfo import ZoneInfo
from urllib.parse import quote
import httpx
from telegram import Update
from telegram.ext import Application, ContextTypes, MessageHandler, filters

logging.basicConfig(level=logging.INFO)
logging.getLogger("httpx").setLevel(logging.WARNING)
STORES = {"TEST":"Тестовый магазин","00П1":"Гурзуфская","00П2":"Киевская","00П3":"Астраханская","00ПБ":"Богдановка","00PG":"Грэс","00P5":"Заречное","00P7":"Никанорова"}
ALLOWED = {int(x) for x in os.environ["AUDIT_CHAT_IDS"].split(",") if x.strip()}
MAP = {int(k):v for k,v in json.loads(os.getenv("STORE_CHAT_MAP","{}")).items()}
THREADS = {int(k):int(v) for k,v in json.loads(os.environ["STORE_THREAD_MAP"]).items()}
LOCK = asyncio.Lock()
PHOTO_REPO = os.getenv("AUDIT_PHOTO_REPO", "mrShmagen/AuditPhotos")
if PHOTO_REPO not in {"mrShmagen/AuditPhotos", "mrShmagen/Audit"}:
    raise RuntimeError("Invalid photo repository")

def allowed_topic(update):
    msg = update.effective_message
    chat = update.effective_chat.id
    return chat in ALLOWED and msg.is_topic_message and (msg.message_thread_id == THREADS.get(chat) or (chat == -1005907638966 and MAP.get(chat) == 'TEST' and msg.message_thread_id == 22))

async def upload(update: Update, context: ContextTypes.DEFAULT_TYPE):
    chat = update.effective_chat.id
    if not allowed_topic(update): return
    msg = update.effective_message
    store = '00P5' if chat == -1005907638966 and MAP.get(chat) == 'TEST' and msg.message_thread_id == 22 else MAP.get(chat)
    if store not in STORES:
        logging.warning("Unmapped chat=%s", chat)
        return
    if msg.photo:
        media = msg.photo[-1]
    elif msg.document and msg.document.mime_type == "image/jpeg":
        media = msg.document
    else: return
    try:
        if media.file_size and media.file_size > 15_000_000: raise ValueError("Файл больше 15 МБ")
        data = bytes(await (await media.get_file()).download_as_bytearray())
        if not data.startswith(b"\xff\xd8"): raise ValueError("Ожидается JPEG")
        day = msg.date.astimezone(ZoneInfo("Europe/Moscow")).date().isoformat()
        path = f"stores/{store}/{day}/{chat}_{msg.message_id}.jpg"
        url = f"https://api.github.com/repos/{PHOTO_REPO}/contents/" + quote(path, safe="/")
        headers = {"Authorization":"Bearer "+os.environ["GITHUB_TOKEN"],"Accept":"application/vnd.github+json","X-GitHub-Api-Version":"2022-11-28"}
        async with LOCK, httpx.AsyncClient(timeout=90, headers=headers) as client:
            response = await client.put(url,json={"message":f"Photo audit {store} {day}","content":base64.b64encode(data).decode("ascii")})
            if response.status_code in (409,422):
                existing = await client.get(url)
                if existing.status_code == 200 and existing.json().get("content"):
                    if base64.b64decode(existing.json()["content"]) == data:
                        logging.info("Already saved: %s", path)
                        return
            response.raise_for_status()
        logging.info("Saved: %s/%s", PHOTO_REPO, path)
    except Exception as exc:
        logging.error("Upload failed chat=%s message=%s type=%s",chat,msg.message_id,type(exc).__name__)

# Test-only outbox. Claim before sending to prevent automatic duplicate delivery.
async def deliver_test(app):
    chat, thread = -1005907638966, 9
    if chat not in ALLOWED or MAP.get(chat) != "TEST" or THREADS.get(chat) != thread:
        return
    url = "https://api.github.com/repos/mrShmagen/Audit/contents/outbox/test.json"
    headers = {"Authorization":"Bearer "+os.environ["GITHUB_TOKEN"],"Accept":"application/vnd.github+json"}
    while True:
        try:
            async with httpx.AsyncClient(timeout=30, headers=headers) as client:
                response = await client.get(url)
                if response.status_code != 404:
                    response.raise_for_status()
                    blob = response.json()
                    job = json.loads(base64.b64decode(blob["content"]))
                    if job.get("status") == "pending" and job.get("store_code") in {"TEST", "00P5"}:
                        message = job.get("text")
                        if not isinstance(message, str) or not 1 <= len(message) <= 3500:
                            raise ValueError("Invalid outbox text")
                        async def save(status, sha):
                            job["status"] = status
                            result = await client.put(url, json={"message":"Test delivery "+status,"sha":sha,"content":base64.b64encode(json.dumps(job,ensure_ascii=False).encode()).decode()})
                            result.raise_for_status()
                            return result.json()["content"]["sha"]
                        sha = await save("sending", blob["sha"])
                        sent = await app.bot.send_message(chat_id=chat,message_thread_id=22 if job['store_code'] == '00P5' else thread,text="🧪 ТЕСТ Pivland Audit\n"+message)
                        job["telegram_message_id"] = sent.message_id
                        await save("sent", sha)
                        logging.info("Test delivery sent message=%s", sent.message_id)
        except Exception as exc:
            logging.error("Test outbox error type=%s", type(exc).__name__)
        await asyncio.sleep(60)

async def start_outbox(app):
    app.bot_data["outbox_task"] = asyncio.create_task(deliver_test(app))

async def stop_outbox(app):
    task = app.bot_data.get("outbox_task")
    if task:
        task.cancel()
        await asyncio.gather(task, return_exceptions=True)

def main():
    if not ALLOWED or not MAP or set(MAP) != set(THREADS) or any(v <= 1 for v in THREADS.values()) or any(k not in ALLOWED or v not in STORES for k,v in MAP.items()):
        raise RuntimeError("Настройте разрешенные чаты и магазины")
    app = Application.builder().token(os.environ["TELEGRAM_BOT_TOKEN"]).post_init(start_outbox).post_stop(stop_outbox).build()
    app.add_handler(MessageHandler(filters.PHOTO | filters.Document.MimeType("image/jpeg"),upload))
    app.run_polling(allowed_updates=["message"], drop_pending_updates=os.getenv("DROP_PENDING_UPDATES") == "1")

if __name__ == "__main__": main()

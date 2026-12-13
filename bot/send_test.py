"""One-shot diagnostic delivery, restricted to the test topic."""
import os
import json
import httpx

CHAT = -1005907638966
THREAD = 9
# Fetch current diagnostic via Contents API; verify the expected blob SHA.
def main():
    allowed = {int(x) for x in os.environ["AUDIT_CHAT_IDS"].split(",") if x.strip()}
    mapping = json.loads(os.environ["STORE_CHAT_MAP"])
    threads = json.loads(os.environ["STORE_THREAD_MAP"])
    if CHAT not in allowed or mapping.get(str(CHAT)) != "TEST" or int(threads.get(str(CHAT), 0)) != THREAD:
        raise ValueError("Test topic not configured")
    import base64
    with httpx.Client(timeout=30) as client:
        response = client.get("https://api.github.com/repos/mrShmagen/Audit/contents/diagnostics/bogdanovka-autotest.json")
        response.raise_for_status()
        blob = response.json()
        if blob.get("sha") != "7982ac72ba256090f94cd7246d88a52218f635fa":
            raise ValueError("Unexpected diagnostic version")
        report = json.loads(base64.b64decode(blob["content"]))
        if report.get("status") != "diagnostic_completed" or report.get("store_code") != "00ПБ":
            raise ValueError("Unexpected report")
        lines = ["🧪 ТЕСТ Pivland Audit - Богдановка", "Исторические фото от 12.12.2026. Не рабочая оценка.", "", f"Фото: {report['photos_reviewed']}. Ракурсы: {report['confirmed_views']} из {report['required_views']}.", "", "📸 Необходимо доснять:"]
        for zone in report["zones"]:
            if zone["confirmed"] < zone["required"]:
                lines.append(f"• {zone['zone']}: {zone['note']}")
        lines.extend(["", "📋 Замечания:"])
        for item in report["findings"]:
            if "продавец" in item["responsibility"]:
                lines.append(f"• {item['category']}: {item['action']}")
        lines.append("\nТестовое сообщение. Исправления сейчас не требуются.")
        token = os.environ["TELEGRAM_BOT_TOKEN"]
        try:
            response = client.post("https://api.telegram.org/bot" + token + "/sendMessage", json={"chat_id":CHAT,"message_thread_id":THREAD,"text":"\n".join(lines)[:3900]})
            result = response.json()
            if response.status_code != 200 or not result.get("ok"):
                print("Telegram rejected message, HTTP", response.status_code)
                return 1
            print("Sent to TEST, message_id:", result["result"]["message_id"])
        except (httpx.HTTPError, ValueError):
            print("Telegram delivery unconfirmed; check chat before retrying")
            return 1
    return 0

if __name__ == "__main__":
    raise SystemExit(main())

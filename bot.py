import os
import json
import re
import time
from datetime import datetime
from contextlib import asynccontextmanager
from dotenv import load_dotenv
from pathlib import Path

import gspread
from openai import OpenAI
from fastapi import FastAPI, Header, HTTPException
from pydantic import BaseModel
from telegram import Update
from telegram.ext import ApplicationBuilder, ContextTypes, MessageHandler, filters

load_dotenv()

# ==============================================================================
# 1. KONFIGURASI API KEYS & TOKENS
# ==============================================================================
OPENROUTER_API_KEY = os.getenv("OPENROUTER_API_KEY")
TELEGRAM_TOKEN = os.getenv("TELEGRAM_TOKEN")
TELEGRAM_CHAT_ID = os.getenv("TELEGRAM_CHAT_ID", "")  
SHORTCUT_SECRET_KEY = os.getenv("SHORTCUT_SECRET_KEY")

openrouter_client = OpenAI(
    base_url="https://openrouter.ai/api/v1",
    api_key=OPENROUTER_API_KEY,
)

FREE_OPENROUTER_MODELS = [
    "openrouter/free",
    "google/gemma-2-9b-it:free",
    "qwen/qwen-2.5-72b-instruct:free",
    "meta-llama/llama-3-8b-instruct:free",
]

# ==============================================================================
# 2. INISIALISASI GOOGLE SHEETS (OAuth)
# ==============================================================================
BASE_DIR = Path(__file__).resolve().parent

client_secret_env = os.getenv("GOOGLE_CLIENT_SECRET")
authorized_user_env = os.getenv("GOOGLE_AUTHORIZED_USER")

if client_secret_env:
    client_cfg = json.loads(client_secret_env)
    if "installed" not in client_cfg and "web" not in client_cfg:
        client_cfg = {"installed": client_cfg}

    auth_user_cfg = json.loads(authorized_user_env) if authorized_user_env else None
    gc, authorized_user = gspread.oauth_from_dict(
        client_cfg,
        authorized_user_info=auth_user_cfg,
    )
else:
    gc = gspread.oauth(
        credentials_filename=str(BASE_DIR / "client_secret.json"),
        authorized_user_filename=str(BASE_DIR / "authorized_user.json"),
    )

sh = gc.open("OMAD_Tracker")
worksheet_omad = sh.worksheet("IN")             # Sheet 1: Log Makanan OMAD
worksheet_workout = sh.worksheet("OUT")  # Sheet 2: Log Olahraga / Workout

# ==============================================================================
# 3. FUNGSI MULTI-MODEL OPENROUTER (OMAD)
# ==============================================================================
def process_nutrition_openrouter(user_input: str) -> str:
    system_instruction = (
        "Kamu adalah asisten pengenal gizi nutrisi makanan. "
        "Tugasmu adalah menganalisis makanan dan mengembalikan hasilnya HANYA dalam format JSON murni "
        "tanpa kata-kata pengantar, tanpa teks penjelas, dan tanpa tanda markdown seperti ```json."
    )

    user_prompt = (
        f"Hitung perkiraan total nutrisi dari porsi makanan berikut: {user_input}\n\n"
        "Kembalikan persis dengan struktur JSON seperti berikut:\n"
        "{\n"
        '  "makanan_parsed": "Ringkasan nama makanan",\n'
        '  "total_kalori": 1000\n'
        "}"
    )

    for model_name in FREE_OPENROUTER_MODELS:
        try:
            print(f"🤖 Mencoba OpenRouter Model: {model_name}...")
            completion = openrouter_client.chat.completions.create(
                model=model_name,
                messages=[
                    {"role": "system", "content": system_instruction},
                    {"role": "user", "content": user_prompt},
                ],
                temperature=0.1,
            )

            if completion.choices and completion.choices[0].message.content:
                res_text = completion.choices[0].message.content.strip()
                if res_text:
                    print(f"✅ Berhasil merespons menggunakan: {model_name}")
                    return res_text
        except Exception as e:
            print(f"⚠️ Model {model_name} gagal/unavailable: {e}")
            time.sleep(1)

    raise Exception("Seluruh model gratisan OpenRouter sedang tidak tersedia.")


# ==============================================================================
# 4. TELEGRAM MESSAGE HANDLER
# ==============================================================================
async def handle_message(update: Update, context: ContextTypes.DEFAULT_TYPE):
    if not update.message or not update.message.text:
        return

    user_text = update.message.text
    print(f"\nPesan masuk dari Telegram: '{user_text}'")

    if user_text.upper().startswith("MANUAL:"):
        try:
            _, data = user_text.split(":", 1)
            items = [item.strip() for item in data.split("|")]
            makanan = items[0]
            kalori = int(items[1])

            worksheet_omad.append_row([
                datetime.now().strftime("%Y-%m-%d %H:%M"),
                kalori,
            ])
            await update.message.reply_text(
                f"*Data Manual Tersimpan!*\n\n• Menu: {makanan}\n• Kalori: {kalori} kcal",
                parse_mode="Markdown",
            )
            return
        except Exception as err:
            print(f"Error Parsing Manual: {err}")
            await update.message.reply_text(
                "Format manual salah!\nGunakan format:\n`MANUAL: Nama Makanan | Kalori`",
                parse_mode="Markdown",
            )
            return

    try:
        raw_text = process_nutrition_openrouter(user_text)
        json_match = re.search(r"\{.*\}", raw_text, re.DOTALL)
        clean_json_str = json_match.group(0) if json_match else raw_text
        data_dict = json.loads(clean_json_str)

        if not isinstance(data_dict, dict):
            raise ValueError("Hasil parser bukan berbentuk dictionary.")

        makanan = data_dict.get("makanan_parsed", user_text)
        kalori = int(data_dict.get("total_kalori", 0))

        worksheet_omad.append_row([
            datetime.now().strftime("%Y-%m-%d %H:%M"),
            kalori,
        ])

        balasan = (
            f"*Log OMAD Terekam!*\n\n"
            f"• Menu: {makanan}\n"
            f"• Kalori: *{kalori} kcal*\n"
        )
        await update.message.reply_text(balasan, parse_mode="Markdown")

    except Exception as e:
        print(f"OPENROUTER ERROR: {e}")
        await update.message.reply_text(
            "Gagal membaca data dari AI OpenRouter.\n\n"
            "Gunakan format input manual sementara:\n"
            "`MANUAL: Nama Makanan | Kalori`",
            parse_mode="Markdown",
        )


# ==============================================================================
# 5. SETUP TELEGRAM APP & FASTAPI LIFESPAN
# ==============================================================================
ptb_app = (
    ApplicationBuilder()
    .token(TELEGRAM_TOKEN)
    .read_timeout(30)
    .connect_timeout(30)
    .get_updates_read_timeout(30)
    .build()
)
ptb_app.add_handler(MessageHandler(filters.TEXT & (~filters.COMMAND), handle_message))


@asynccontextmanager
async def lifespan(app: FastAPI):
    # Jalankan Telegram bot saat FastAPI menyala
    await ptb_app.initialize()
    await ptb_app.start()
    await ptb_app.updater.start_polling(drop_pending_updates=True)
    print("Bot Food Track + FastAPI Workout Webhook berjalan...")
    yield
    # Matikan Telegram bot dengan bersih saat server berhenti
    await ptb_app.updater.stop()
    await ptb_app.stop()
    await ptb_app.shutdown()


api = FastAPI(lifespan=lifespan)

@api.get("/")
def health_check():
    return {"status": "running"}


# ==============================================================================
# 6. ENDPOINT WORKOUT UNTUK APPLE SHORTCUTS -> SHEET 2
# ==============================================================================
class WorkoutPayload(BaseModel):
    workout_type: str = "Walking"
    start_date: str            # Contoh dari Shortcuts: "2026-12-01 17:30"
    duration_minutes: float = 0.0
    distance_km: float = 0.0
    calories_kcal: float = 0.0
    source: str = "Strava"


from fastapi import FastAPI, Header, HTTPException, Request


def parse_number(val, default=0):
    if val is None or val == "":
        return default
    if isinstance(val, (int, float)):
        return round(float(val), 3)
    if isinstance(val, str):
        lines = [line.strip().replace(",", ".") for line in val.splitlines() if line.strip()]
        nums = []
        for line in lines:
            try:
                nums.append(float(line))
            except ValueError:
                pass
        if nums:
            # Ambil nilai non-nol terakhir jika ada beberapa baris angka
            non_zero = [n for n in nums if n != 0]
            chosen = non_zero[-1] if non_zero else nums[-1]
            return round(chosen, 3)
    return default


@api.post("/workout")
async def receive_workout(
    request: Request,
    x_api_key: str | None = Header(default=None),
):
    if x_api_key != SHORTCUT_SECRET_KEY:
        raise HTTPException(status_code=401, detail="Unauthorized")

    try:
        body = await request.json()
    except Exception:
        body = {}

    if not isinstance(body, dict):
        body = {}

    now = datetime.now()
    hari_ini = now.strftime("%Y-%m-%d")
    waktu_catat = now.strftime("%Y-%m-%d %H:%M")

    steps_raw = body.get("Steps", body.get("steps", 0))
    distance_raw = body.get("Distance", body.get("distance_km", body.get("distance", 0.0)))

    steps_val = int(round(parse_number(steps_raw, default=0)))
    distance_val = round(parse_number(distance_raw, default=0.0), 3)

    existing_rows = worksheet_workout.get_all_values()
    target_row_idx = None

    # Cari baris yang sudah ada untuk tanggal hari ini (mulai dari baris ke-2 setelah header)
    for idx, row in enumerate(existing_rows[1:], start=2):
        if row and str(row[0]).startswith(hari_ini):
            target_row_idx = idx
            existing_steps = str(row[1]) if len(row) > 1 else ""
            existing_dist = str(row[2]) if len(row) > 2 else ""

            if existing_steps == str(steps_val) and existing_dist == str(distance_val):
                return {
                    "status": "no_change",
                    "tanggal": hari_ini,
                    "steps": steps_val,
                    "distance_km": distance_val,
                }
            break

    if target_row_idx is not None:
        worksheet_workout.update(
            f"A{target_row_idx}:C{target_row_idx}",
            [[waktu_catat, steps_val, distance_val]],
        )
        action_status = "updated"
    else:
        worksheet_workout.append_row([waktu_catat, steps_val, distance_val])
        action_status = "inserted"

    if TELEGRAM_CHAT_ID:
        try:
            label = "Diperbarui" if action_status == "updated" else "Dicatat"
            await ptb_app.bot.send_message(
                chat_id=TELEGRAM_CHAT_ID,
                text=(
                    f"🏃 *Aktivitas Harian {label} (Sheet 2)*\n"
                    f"• Waktu: `{waktu_catat}`\n"
                    f"• Steps: *{steps_val}*\n"
                    f"• Distance: *{distance_val} km*"
                ),
                parse_mode="Markdown",
            )
        except Exception as tg_err:
            print(f"⚠️ Gagal kirim notifikasi Telegram: {tg_err}")

    return {
        "status": action_status,
        "tanggal": waktu_catat,
        "steps": steps_val,
        "distance_km": distance_val,
    }

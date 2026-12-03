import logging
import os
import random
import sqlite3
from decimal import Decimal, InvalidOperation

import vk_api
from vk_api.keyboard import VkKeyboard, VkKeyboardColor
from vk_api.longpoll import VkEventType, VkLongPoll

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
)
logger = logging.getLogger("sferabank")

VK_TOKEN = os.environ["VK_TOKEN"].strip()
GROUP_ID = int(os.environ.get("GROUP_ID", "243934840").strip())
REQUIRE_MEMBER = os.environ.get("REQUIRE_MEMBER", "0").strip() == "1"
DB_PATH = os.environ.get("DB_PATH", "data/bank.sqlite").strip()
CURRENCY = os.environ.get("CURRENCY", "СФР").strip()

# Состояние диалога в памяти: {vk_id: {"step": "...", "target": "..."}}
user_states: dict[int, dict[str, str | None]] = {}


def get_db() -> sqlite3.Connection:
    db_dir = os.path.dirname(DB_PATH)
    if db_dir:
        os.makedirs(db_dir, exist_ok=True)
    conn = sqlite3.connect(DB_PATH, timeout=10)
    conn.row_factory = sqlite3.Row
    return conn


def init_db() -> None:
    conn = get_db()
    try:
        conn.executescript(
            """
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                vk_id INTEGER NOT NULL UNIQUE,
                full_name TEXT NOT NULL,
                card_number TEXT NOT NULL UNIQUE,
                balance TEXT NOT NULL DEFAULT '100.00',
                is_blocked INTEGER NOT NULL DEFAULT 0,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS transactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                from_vk_id INTEGER,
                to_vk_id INTEGER,
                amount TEXT NOT NULL,
                type TEXT NOT NULL,
                comment TEXT,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            );
            """
        )
        conn.commit()
    finally:
        conn.close()


def main_keyboard() -> str:
    kb = VkKeyboard(one_time=False)
    kb.add_button("Мой счёт", color=VkKeyboardColor.PRIMARY)
    kb.add_button("Перевести", color=VkKeyboardColor.POSITIVE)
    kb.add_line()
    kb.add_button("История", color=VkKeyboardColor.SECONDARY)
    return kb.get_keyboard()


def cancel_keyboard() -> str:
    kb = VkKeyboard(one_time=True)
    kb.add_button("Отмена", color=VkKeyboardColor.NEGATIVE)
    return kb.get_keyboard()


def generate_card_number(cur: sqlite3.Cursor) -> str:
    while True:
        digits = "".join(str(random.randint(0, 9)) for _ in range(16))
        card = " ".join(digits[i : i + 4] for i in range(0, 16, 4))
        cur.execute("SELECT id FROM users WHERE card_number = ?", (card,))
        if not cur.fetchone():
            return card


def get_or_create_user(vk, vk_id: int) -> dict:
    conn = get_db()
    try:
        cur = conn.cursor()
        cur.execute("SELECT * FROM users WHERE vk_id = ?", (vk_id,))
        row = cur.fetchone()
        if row:
            return dict(row)

        info = vk.users.get(user_ids=vk_id)[0]
        full_name = (
            f"{info.get('first_name', '')} {info.get('last_name', '')}".strip()
            or f"ID {vk_id}"
        )
        card = generate_card_number(cur)

        cur.execute(
            "INSERT INTO users (vk_id, full_name, card_number, balance) VALUES (?, ?, ?, ?)",
            (vk_id, full_name, card, "100.00"),
        )
        cur.execute(
            """
            INSERT INTO transactions (from_vk_id, to_vk_id, amount, type, comment)
            VALUES (?, ?, ?, ?, ?)
            """,
            (None, vk_id, "100.00", "deposit", "Приветственный бонус Сфера Банка"),
        )
        conn.commit()

        cur.execute("SELECT * FROM users WHERE vk_id = ?", (vk_id,))
        return dict(cur.fetchone())
    finally:
        conn.close()


def is_group_member(vk, vk_id: int) -> bool:
    if not REQUIRE_MEMBER:
        return True
    try:
        res = vk.groups.isMember(group_id=GROUP_ID, user_id=vk_id)
        return bool(res)
    except Exception as exc:
        logger.warning("Ошибка проверки участника группы %s: %s", GROUP_ID, exc)
        return True


def send_msg(vk, vk_id: int, text: str, keyboard: str | None = None) -> None:
    params = {
        "user_id": vk_id,
        "message": text,
        "random_id": random.randint(1, 2_147_483_647),
    }
    if keyboard:
        params["keyboard"] = keyboard
    vk.messages.send(**params)


def format_account(user: dict) -> str:
    status = "Заблокирован" if user["is_blocked"] else "Активен"
    bal = Decimal(user["balance"]).quantize(Decimal("0.01"))
    return (
        "🏦 Сфера Банк — Ваш счёт\n"
        f"Клиент: {user['full_name']}\n"
        f"Карта: {user['card_number']}\n"
        f"Баланс: {bal} {CURRENCY}\n"
        f"Статус: {status}"
    )


def format_history(vk_id: int) -> str:
    conn = get_db()
    try:
        cur = conn.cursor()
        cur.execute(
            """
            SELECT * FROM transactions
            WHERE from_vk_id = ? OR to_vk_id = ?
            ORDER BY id DESC LIMIT 7
            """,
            (vk_id, vk_id),
        )
        rows = [dict(r) for r in cur.fetchall()]
    finally:
        conn.close()

    if not rows:
        return "История операций пока пуста."

    lines = ["📜 Последние операции:"]
    for r in rows:
        amt = Decimal(r["amount"]).quantize(Decimal("0.01"))
        if r["type"] == "transfer":
            if r["from_vk_id"] == vk_id:
                lines.append(f"• −{amt} {CURRENCY} → ID {r['to_vk_id']}")
            else:
                lines.append(f"• +{amt} {CURRENCY} ← ID {r['from_vk_id']}")
        elif r["type"] == "deposit":
            lines.append(f"• +{amt} {CURRENCY} (пополнение)")
        elif r["type"] == "withdraw":
            lines.append(f"• −{amt} {CURRENCY} (списание)")
    return "\n".join(lines)


def process_transfer(vk, sender_vk_id: int, target_raw: str, amount_raw: str) -> str:
    target_digits = "".join(ch for ch in (target_raw or "") if ch.isdigit())

    try:
        amount = Decimal((amount_raw or "").replace(",", ".").strip()).quantize(
            Decimal("0.01")
        )
    except (InvalidOperation, ValueError):
        return "Введите корректную сумму числом, например: 50 или 12.50"

    if amount <= Decimal("0.00"):
        return "Сумма перевода должна быть больше нуля."

    conn = get_db()
    try:
        conn.execute("BEGIN IMMEDIATE")
        cur = conn.cursor()
        cur.execute("SELECT * FROM users WHERE vk_id = ?", (sender_vk_id,))
        sender_row = cur.fetchone()
        if not sender_row or sender_row["is_blocked"]:
            conn.rollback()
            return "Ваш счёт заблокирован или не найден."
        sender = dict(sender_row)

        if len(target_digits) == 16:
            formatted_card = " ".join(target_digits[i : i + 4] for i in range(0, 16, 4))
            cur.execute("SELECT * FROM users WHERE card_number = ?", (formatted_card,))
        elif target_digits:
            cur.execute("SELECT * FROM users WHERE vk_id = ?", (int(target_digits),))
        else:
            conn.rollback()
            return "Укажите номер карты (16 цифр) или VK ID получателя."

        receiver_row = cur.fetchone()
        if not receiver_row:
            conn.rollback()
            return "Получатель не найден в базе Сфера Банка."
        receiver = dict(receiver_row)

        if receiver["vk_id"] == sender_vk_id:
            conn.rollback()
            return "Нельзя перевести средства самому себе."
        if receiver["is_blocked"]:
            conn.rollback()
            return "Счёт получателя заблокирован."

        sender_bal = Decimal(sender["balance"])
        receiver_bal = Decimal(receiver["balance"])
        if sender_bal < amount:
            conn.rollback()
            return (
                f"Недостаточно средств. На балансе: "
                f"{sender_bal.quantize(Decimal('0.01'))} {CURRENCY}."
            )

        new_sender_bal = str((sender_bal - amount).quantize(Decimal("0.01")))
        new_receiver_bal = str((receiver_bal + amount).quantize(Decimal("0.01")))
        amt_str = str(amount)

        cur.execute(
            "UPDATE users SET balance = ? WHERE vk_id = ?",
            (new_sender_bal, sender_vk_id),
        )
        cur.execute(
            "UPDATE users SET balance = ? WHERE vk_id = ?",
            (new_receiver_bal, receiver["vk_id"]),
        )
        cur.execute(
            """
            INSERT INTO transactions (from_vk_id, to_vk_id, amount, type, comment)
            VALUES (?, ?, ?, ?, ?)
            """,
            (sender_vk_id, receiver["vk_id"], amt_str, "transfer", "Перевод через бота"),
        )
        conn.commit()

        send_msg(
            vk,
            receiver["vk_id"],
            (
                f"💸 Вам поступил перевод: +{amount} {CURRENCY}\n"
                f"От: {sender['full_name']} (ID {sender_vk_id})"
            ),
            main_keyboard(),
        )
        return (
            "✅ Перевод выполнен!\n"
            f"Получатель: {receiver['full_name']} ({receiver['card_number']})\n"
            f"Сумма: {amount} {CURRENCY}"
        )
    except Exception:
        conn.rollback()
        raise
    finally:
        conn.close()


def handle_message(vk, vk_id: int, text: str) -> None:
    text = (text or "").strip()

    if not is_group_member(vk, vk_id):
        send_msg(
            vk,
            vk_id,
            "Доступ к Сфера Банку открыт только участникам сообщества. "
            "Вступите в группу и напишите снова.",
        )
        return

    user = get_or_create_user(vk, vk_id)
    if user["is_blocked"]:
        send_msg(vk, vk_id, "Ваш счёт временно заблокирован.")
        return

    if text.lower() == "отмена":
        user_states.pop(vk_id, None)
        send_msg(vk, vk_id, "Действие отменено.", main_keyboard())
        return

    state = user_states.get(vk_id)
    if state:
        if state["step"] == "wait_target":
            state["target"] = text
            state["step"] = "wait_amount"
            send_msg(
                vk,
                vk_id,
                f"Введите сумму перевода в {CURRENCY}:",
                cancel_keyboard(),
            )
            return

        if state["step"] == "wait_amount":
            target = str(state.get("target") or "")
            user_states.pop(vk_id, None)
            result = process_transfer(vk, vk_id, target, text)
            send_msg(vk, vk_id, result, main_keyboard())
            return

    lower = text.lower()
    if lower in ("начать", "старт", "меню", "мой счёт", "мой счет", "баланс"):
        user = get_or_create_user(vk, vk_id)
        send_msg(vk, vk_id, format_account(user), main_keyboard())
    elif lower in ("перевести", "перевод"):
        user_states[vk_id] = {"step": "wait_target", "target": None}
        send_msg(
            vk,
            vk_id,
            "Введите номер карты (16 цифр) или VK ID получателя:",
            cancel_keyboard(),
        )
    elif lower in ("история", "выписка"):
        send_msg(vk, vk_id, format_history(vk_id), main_keyboard())
    else:
        send_msg(
            vk,
            vk_id,
            "Выберите действие на клавиатуре:\n"
            "• «Мой счёт» — карта и баланс\n"
            "• «Перевести» — перевод другому клиенту\n"
            "• «История» — последние операции",
            main_keyboard(),
        )


def run() -> None:
    init_db()
    vk_session = vk_api.VkApi(token=VK_TOKEN)
    vk = vk_session.get_api()
    longpoll = VkLongPoll(vk_session, group_id=GROUP_ID)
    logger.info("Бот Сфера Банка запущен (GROUP_ID=%s)", GROUP_ID)

    for event in longpoll.listen():
        if event.type == VkEventType.MESSAGE_NEW and event.to_me:
            try:
                handle_message(vk, event.user_id, event.text)
            except Exception as exc:
                logger.exception(
                    "Ошибка при обработке сообщения от %s: %s", event.user_id, exc
                )


if __name__ == "__main__":
    run()

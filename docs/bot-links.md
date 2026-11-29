# NeuroGPT: ссылки, которые открывают приложение на нужном экране

Везде одно и то же значение экрана, например `plans-pro` или `video-kling`. Меняется только то, куда его вставить.
Ниже `app.example.com` это ваш `TELEGRAM_WEBAPP_URL`, `neurogpt_bot` это имя бота, `app` это short name Mini App из BotFather.

## Куда что вставлять

| Где кнопка или ссылка | Что вставлять | Пример |
|---|---|---|
| Inline-кнопка под сообщением бота (`inline_keyboard`, поле `web_app.url`) | URL вебаппа + `?startapp=<экран>` | `{"text":"Подписка Pro","web_app":{"url":"https://app.example.com/?startapp=plans-pro"}}` |
| Кнопка меню бота (`setChatMenuButton`, тип `web_app`) | то же, обычно без экрана | `https://app.example.com/` |
| Reply-клавиатура (`keyboard`, кнопка с `web_app`) | то же, что inline | `https://app.example.com/?startapp=video` |
| Ссылка в тексте, посте канала, рекламе, в другом боте | прямая ссылка на Mini App | `https://t.me/neurogpt_bot/app?startapp=plans-pro` |
| То же, если в BotFather настроен Main App, а short name нет | | `https://t.me/neurogpt_bot?startapp=plans-pro` |
| Ссылка, которая сначала пишет боту `/start`, а бот присылает кнопку | `?start=<экран>` | `https://t.me/neurogpt_bot?start=plans-pro` |
| Inline-кнопка с `url` (не `web_app`) | только прямая ссылка t.me, вебапп по обычному URL так не авторизуется | `{"text":"Открыть","url":"https://t.me/neurogpt_bot/app?startapp=profile"}` |

Важно:
- Кнопка `web_app` открывает вебапп с данными входа Telegram только в личке с ботом. В группах и каналах используйте прямую ссылку `t.me/...?startapp=`.
- В значении экрана допустимы только латиница, цифры, `_` и `-`, до 64 символов.
- Для web_app кнопок можно дописать готовый текст запроса: `https://app.example.com/?startapp=image&prompt=Кот%20в%20космосе` (текст в URL-кодировке). В прямых ссылках t.me текст передать нельзя, это ограничение Telegram.
- Реферальные ссылки не меняются: `https://t.me/neurogpt_bot?start=friend_<telegram_id>`.
- Неизвестное значение просто открывает главную.

## Экраны

| Экран | Что откроется |
|---|---|
| `home` | Главная |
| `gallery` | Фотосеты |
| `profile` | Профиль |
| `history` | История операций (из профиля) |
| `image` | Главная, вкладка «Фото» |
| `video` | Главная, вкладка «Видео» |
| `song` или `music` | Главная, музыкальная студия «Песня» |
| `tools` | Главная, вкладка «Ещё» (инструменты) |
| `image-<модель>` | «Фото» с выбранной моделью: `image-auto`, `image-quick`, `image-detail`, `image-photo` |
| `video-<модель>` | «Видео» с выбранной моделью: `video-seedance-mini`, `video-veo-lite`, `video-veo-fast`, `video-kling`, `video-veo` |
| `song-<модель>` или `music-<модель>` | «Песня» с выбранной моделью: `song-suno-v6`, `song-suno-v6-mini`, `song-suno-v6-wild` |
| `models`, `models-video` | Список моделей (фото или видео) |
| `more` | Настройки генерации (стиль, «без чего») |
| `tool-<инструмент>` | Окно инструмента: `tool-upscale`, `tool-remove_bg`, `tool-replace_bg`, `tool-remove_object`, `tool-retouch`, `tool-restore`, `tool-colorize`, `tool-stylize`, `tool-sticker`, `tool-avatar`, `tool-product`, `tool-animate` |
| `photoset-<номер>` | Конкретный фотосет, номер виден в админке (Фотосеты и новости) |
| `invite` | «Пригласить друга» |
| `topup` | Пополнение токенов |
| `topup-<токены>` | Пополнение с выбранным пакетом: `topup-100`, `topup-500`, `topup-1500`, `topup-5000` |
| `plans`, `plans-plus`, `plans-pro` | Подписки, с выбранным тарифом |
| `plans-pro-year`, `plans-plus-year` | Подписка с периодом «Год» |
| `plans-<id>` | Предложение подписки по номеру строки в `shop` |
| `shop-<id>` | Конкретный товар из `shop`, пакет токенов или подписка |
| `result-<номер>` | Конкретная работа пользователя (только своя) |
| `answer-<номер>` | Markdown-ридер ответа из `query_logs` |
| `admin` | Админка (только для админов, остальные попадут на главную) |
| `admin-<раздел>` | Раздел админки: `dashboard`, `content`, `models`, `tools`, `showcase`, `pricing`, `settings`, `payments`, `theme`, `users` |

Если модель требует подписку, которой у пользователя нет, откроется экран подписок с нужным тарифом.
Если модель, инструмент или фотосет выключены в админке, откроется соответствующая вкладка без окна.

## Музыкальная студия

- Web App: `https://app.example.com/?startapp=song`.
- Прямая ссылка Telegram: `https://t.me/neurogpt_bot/app?startapp=song-suno-v6-mini`.
- Web App с моделью и готовой идеей песни: `https://app.example.com/?startapp=song-suno-v6-mini&prompt=Ночной%20джаз` (текст передавайте в URL-кодировке).

Музыкальные ссылки работают, когда студия включена (`FEATURE_SONGS=true`) и есть активные модели Suno.

## Товар из магазина

- Ссылка для кнопки `web_app` и браузера: `https://app.example.com/?startapp=shop&id=123`, где `123` — `shop.id`.
- Прямая ссылка Mini App: `https://t.me/neurogpt_bot/app?startapp=shop-123`. Для команды бота: `https://t.me/neurogpt_bot?start=shop-123`.
- В браузере открывается карточка с названием, ценой и кнопкой перехода в Telegram. В Telegram открывается оформление выбранного пакета или подписки. Для выключенного товара карточка показывает, что покупка недоступна.
- Старые ссылки `https://app.example.com/pay/123` и `?startapp=pay-123` ведут к тому же товару.

## Markdown-ридер ответа

- В кнопке `web_app` под ответом используйте `https://app.example.com/answer?id=123`, где `123` — `query_logs.id`. Через Telegram ответ доступен автору и администратору.
- Для Mini App также подходит `https://t.me/neurogpt_bot/app?startapp=answer-123`.
- Для обычной ссылки используйте `https://app.example.com/answer?id=123&sig=<подпись>`. Подпись — первые 32 шестнадцатеричных символа HMAC-SHA256 от строки `answer:123` с токеном бота в качестве ключа. Любой, у кого есть подписанная ссылка, может прочитать этот ответ.

## Актуальный список с вашими доменами

На сервере: `docker compose exec app php artisan telegram:links`
Команда печатает таблицу с готовыми URL для web_app кнопок и прямыми ссылками, включая все включённые модели, инструменты и фотосеты из базы.

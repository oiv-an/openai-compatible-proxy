# Универсальный API Прокси

Этот скрипт представляет собой универсальный прокси-сервер для API, который позволяет перенаправлять запросы к различным AI сервисам с возможностью логирования, отслеживания использования и расчета стоимости.

## Особенности

- 🔄 **Универсальность**: Работает с любым API совместимым с OpenAI форматом
- 🔐 **Безопасность**: Ключ доступа для защиты от несанкционированного использования
- 📊 **Логирование**: Опциональное логирование запросов и ответов
- 💰 **Расчет стоимости**: Автоматический расчет стоимости на основе цен из внешних источников
- ⚙️ **Гибкая настройка**: Все параметры настраиваются через JSON файл конфигурации

## Установка и настройка

### 1. Клонирование репозитория

```bash
git clone <repository-url>
cd universal-api-proxy
```

### 2. Настройка конфигурации

Скопируйте пример конфигурационного файла:

```bash
cp config.example.json config.json
```

Отредактируйте `config.json` согласно вашим потребностям:

```json
{
    "security": {
        "access_key": "your-secret-key",
        "enable_logging": false
    },
    "proxy": {
        "target_base_url": "https://api.example.com/v1",
        "target_name": "Example API"
    },
    "pricing": {
        "source_url": "https://openrouter.ai/api/v1/models",
        "cache_file": "pricing_cache.json",
        "cache_ttl": 86400
    },
    "logging": {
        "log_file": "traffic.log",
        "max_log_size": 524288
    },
    "token_settings": {
        "max_context_tokens": 200000,
        "prompt_divisor": 3.5,
        "completion_divisor": 14.0
    },
    "headers": {
        "referer": "https://example.com",
        "title": "Universal Proxy"
    }
}
```

### 3. Развертывание

Разместите файлы на веб-сервере с поддержкой PHP 7.4+.

## Описание параметров конфигурации

### security
- `access_key`: Секретный ключ для доступа к прокси
- `enable_logging`: Включить/выключить логирование

### proxy
- `target_base_url`: Базовый URL целевого API
- `target_name`: Отображаемое имя целевого сервиса

### pricing
- `source_url`: URL для получения цен на модели
- `cache_file`: Имя файла для кэширования цен
- `cache_ttl`: Время жизни кэша в секундах

### logging
- `log_file`: Имя файла логов
- `max_log_size`: Максимальный размер файла логов в байтах

### token_settings
- `max_context_tokens`: Максимальное количество токенов контекста
- `prompt_divisor`: Делитель для расчета входящих токенов
- `completion_divisor`: Делитель для расчета исходящих токенов

### headers
- `referer`: Referer заголовок для запросов
- `title`: Заголовок X-Title для запросов

## Использование

### Базовые запросы

Для доступа к прокси используйте ваш ключ доступа:

```bash
curl -X POST "http://your-domain.com/index.php?key=your-secret-key" \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer your-api-key" \
  -d '{
    "model": "gpt-3.5-turbo",
    "messages": [{"role": "user", "content": "Hello!"}]
  }'
```

### Работа с конкретными эндпоинтами

```bash
# Запрос к models endpoint
curl "http://your-domain.com/index.php/models?key=your-secret-key"

# Запрос к chat/completions
curl -X POST "http://your-domain.com/index.php/chat/completions?key=your-secret-key" \
  -H "Content-Type: application/json" \
  -d '{"model": "gpt-3.5-turbo", "messages": [{"role": "user", "content": "Hello"}]}'
```

### Мониторинг и управление

- **Дашборд**: `http://your-domain.com/index.php` (отображает статус и настройки)
- **Очистка логов**: `http://your-domain.com/index.php?action=clear&key=your-secret-key`
- **Просмотр логов**: `http://your-domain.com/index.php?action=poll&key=your-secret-key`

## Примеры конфигураций

### OpenAI

```json
{
    "proxy": {
        "target_base_url": "https://api.openai.com/v1",
        "target_name": "OpenAI"
    },
    "headers": {
        "referer": "https://chat.openai.com",
        "title": "OpenAI Proxy"
    }
}
```

### Claude (Anthropic)

```json
{
    "proxy": {
        "target_base_url": "https://api.anthropic.com/v1",
        "target_name": "Claude"
    },
    "headers": {
        "referer": "https://claude.ai",
        "title": "Claude Proxy"
    }
}
```

### Google Gemini

```json
{
    "proxy": {
        "target_base_url": "https://generativelanguage.googleapis.com/v1beta",
        "target_name": "Google Gemini"
    },
    "headers": {
        "referer": "https://aistudio.google.com",
        "title": "Gemini Proxy"
    }
}
```

## Безопасность

1. **Измените ключ доступа** по умолчанию
2. **Ограничьте доступ** к файлу конфигурации через веб-сервер
3. **Используйте HTTPS** для передачи данных
4. **Регулярно проверяйте логи** на предмет подозрительной активности

## Требования

- PHP 7.4 или выше
- Расширение cURL
- Веб-сервер (Apache, Nginx и т.д.)

## Лицензия

MIT License

## Поддержка

При возникновении проблем создайте issue в репозитории.
# Instagram подключается только через Instagram Login

Статус: superseded by [ADR 0003](0003-instagram-via-unified-login.md).

Вход через Facebook Login и привязанную страницу (`instagram_basic`) убран. Канал Instagram подключается через Business Login for Instagram с правами `instagram_business_*`: один вход — один профиль, без страницы Facebook. Это совпадает с планом App Review и не требует, чтобы профиль был привязан к странице. Цена: у Instagram свой App ID/Secret, отличные от Meta App ID, и свой цикл продления токена (`ig_refresh_token`).

<?php

return [
    'required' => 'Поле «:attribute» обязательно для заполнения.',
    'email' => 'Поле «:attribute» должно быть действительным адресом электронной почты.',
    'string' => 'Поле «:attribute» должно быть строкой.',
    'integer' => 'Поле «:attribute» должно быть целым числом.',
    'array' => 'Поле «:attribute» должно быть массивом.',
    'in' => 'Выбранное значение для «:attribute» недопустимо.',
    'max' => [
        'string' => 'Поле «:attribute» не должно превышать :max символов.',
    ],
    'between' => [
        'numeric' => 'Поле «:attribute» должно быть между :min и :max.',
    ],
    'attributes' => [
        'name' => 'название аккаунта',
        'email' => 'адрес электронной почты',
        'imap_host' => 'сервер IMAP',
        'imap_port' => 'порт IMAP',
        'imap_encryption' => 'шифрование IMAP',
        'imap_username' => 'имя пользователя IMAP',
        'imap_password' => 'пароль IMAP',
        'smtp_host' => 'сервер SMTP',
        'smtp_port' => 'порт SMTP',
        'smtp_encryption' => 'шифрование SMTP',
        'smtp_username' => 'имя пользователя SMTP',
        'smtp_password' => 'пароль SMTP',
        'app_locale' => 'язык',
        'unread_display' => 'отображение счётчика',
    ],
];

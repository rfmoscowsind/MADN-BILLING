<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="public-registration" content="{{ config('identity.public_registration') ? 'enabled' : 'disabled' }}">
    <title>MADN ISP OS</title>
    @vite('resources/js/app.ts')
</head>
<body>
    <div id="app"></div>
    <noscript>Aktifkan JavaScript untuk melihat status aplikasi.</noscript>
</body>
</html>

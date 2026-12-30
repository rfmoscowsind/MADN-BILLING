<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MADN Network · {{ isset($portal) ? 'Ringkasan' : 'Masuk' }}</title>
@vite('resources/js/app.ts')
</head>
<body>
<div id="app" data-state="{{ json_encode(['portal'=>$portal ?? null, 'csrf'=>csrf_token(), 'error'=>$errors->first(), 'phone'=>old('phone', '')]) }}"></div>
</body>
</html>

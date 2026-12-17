<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Inverno</title>
    @if ($ok)
    @vite('resources/js/public.ts')
    @endif
</head>
<body><main>{{ $ok ? 'OK' : 'Unavailable' }}</main></body>
</html>

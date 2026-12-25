<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>RailMaster — расчёт тарифа</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>body { margin: 0; background: #eef2f7; }</style>
    </head>
    <body>
        <div id="app"></div>
    </body>
</html>

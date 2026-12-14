<!DOCTYPE html>
<html lang="pt-BR" class="h-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('code') · {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ asset('omah/css/style.css') }}">
</head>
<body class="vh-100">
    <div class="fix-wrapper">
        <div class="container">
            <div class="row justify-content-center align-items-center">
                <div class="col-md-6">
                    <div class="form-input-content text-center error-page">
                        <h1 class="error-text font-weight-bold">@yield('code')</h1>
                        <h4><i class="fa fa-exclamation-triangle text-warning"></i> @yield('message')</h4>
                        <p>@yield('detail')</p>
                        <div><a class="btn btn-primary" href="{{ url('/app') }}">Voltar ao painel</a></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>

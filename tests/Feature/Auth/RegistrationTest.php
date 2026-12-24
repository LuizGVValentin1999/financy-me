<?php

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'house_action' => 'create',
        'house_name' => 'Casa teste',
        'house_code' => 'casa_teste',
        'house_password' => 'senha123',
    ]);

    $response->assertSessionHasNoErrors();
    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration can be turned off', function () {
    // As rotas nascem na subida da aplicação: sobe de novo com o cadastro desligado.
    putenv('REGISTRATION_ENABLED=false');
    $_ENV['REGISTRATION_ENABLED'] = $_SERVER['REGISTRATION_ENABLED'] = 'false';

    try {
        $this->refreshApplication();
        $this->artisan('migrate');

        expect(app('router')->has('register'))->toBeFalse();

        // Rota inexistente para visitante cai no login (fallback do app).
        $this->get('/register')->assertRedirect(route('login'));
        $this->post('/register', [
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'house_action' => 'create',
            'house_name' => 'Casa do intruso',
            'house_code' => 'intruso',
            'house_password' => 'password',
        ]);
        expect(\App\Models\User::query()->where('email', 'intruso@example.com')->exists())->toBeFalse();

        $this->get('/login')->assertOk();
    } finally {
        putenv('REGISTRATION_ENABLED');
        unset($_ENV['REGISTRATION_ENABLED'], $_SERVER['REGISTRATION_ENABLED']);
    }
});

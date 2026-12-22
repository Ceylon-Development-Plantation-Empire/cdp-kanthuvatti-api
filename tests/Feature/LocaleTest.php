<?php

it('answers in Tamil or English as asked', function () {
    actingAsWithPermissions([]);
    $body = ['current_password' => 'wrong', 'password' => 'N3w#secret', 'password_confirmation' => 'N3w#secret'];

    $this->withHeader('Accept-Language', 'ta-IN')->postJson('/api/v1/change-password', $body)
        ->assertStatus(422)->assertJsonPath('message', 'தற்போதைய கடவுச்சொல் தவறானது');
    $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/change-password', $body)
        ->assertStatus(422)->assertJsonPath('message', 'Current password is incorrect');
});

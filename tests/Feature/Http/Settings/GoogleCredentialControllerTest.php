<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Models\User;
use Google\Client;
use Google\Service\Calendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class GoogleCredentialControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_coach_can_start_google_calendar_connection_and_store_oauth_state(): void
    {
        // Arrange
        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();

        // Act
        $response = $this->actingAs($coach)
            ->get('/settings/google-calendar/connect');

        // Assert
        $response->assertSessionHas('google_calendar_oauth');
        $response->assertSessionHas('google_calendar_oauth.user_id', $coach->id);
        $response->assertSessionHas('google_calendar_oauth.created_at', $now->timestamp);

        $state = session('google_calendar_oauth.state');
        $this->assertIsString($state);
        $this->assertSame(64, strlen($state));

        $response->assertRedirect();

        $redirectUrl = $response->headers->get('Location');
        $this->assertIsString($redirectUrl);
        $this->assertSame('https', parse_url($redirectUrl, PHP_URL_SCHEME));
        $this->assertSame('accounts.google.com', parse_url($redirectUrl, PHP_URL_HOST));
        $this->assertSame('/o/oauth2/v2/auth', parse_url($redirectUrl, PHP_URL_PATH));

        $query = parse_url($redirectUrl, PHP_URL_QUERY);
        $this->assertIsString($query);
        parse_str($query, $parameters);

        $this->assertSame($state, $parameters['state']);
    }

    public function test_coach_can_complete_google_calendar_callback_and_save_credentials(): void
    {
        // Arrange

        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $state = 'test-oauth-state';

        $code = 'test-authorization-code';

        $coach = User::factory()->coach()->inProgress()->create();

        $tokens = [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();

        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn(['sub' => 'test-sub']);

        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => $state,
                'code' => $code,
            ]));

        // Assert
        $response->assertRedirect(route('settings.availability.index'));
        $this->assertDatabaseHas('google_credentials', [
            'access_token' => 'test-access-token',
            'refresh_token' => 'test-refresh-token',
            'google_sub' => 'test-sub',
            'expires_at' => $now->copy()->addSeconds(3600)->toDateTimeString(),
            'calendar_id' => 'primary',
            'connected_at' => now()->toDateTimeString(),
        ]);
        $response->assertSessionMissing('google_calendar_oauth');
    }

    public function test_callback_rejects_a_mismatched_state(): void
    {
        // Arrange

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $state = 'test-oauth-state';
        $code = 'test-authorization-code';

        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldNotReceive('fetchAccessTokenWithAuthCode');
        $client->shouldNotReceive('verifyIdToken');

        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => 'different-state',
                'code' => $code,
            ]));

        // Assert
        $response->assertForbidden();
        $response->assertSessionMissing('google_calendar_oauth');
        $this->assertDatabaseMissing('google_credentials', [
            'user_id' => $coach->id,
        ]);
    }

    public function test_callback_rejects_a_missing_authorization_code(): void
    {
        // Arrange

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $state = 'test-oauth-state';

        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldNotReceive('fetchAccessTokenWithAuthCode');
        $client->shouldNotReceive('verifyIdToken');

        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => $state,
            ]));

        // Assert
        $response->assertStatus(400);
        $response->assertSessionMissing('google_calendar_oauth');
        $this->assertDatabaseMissing('google_credentials', [
            'user_id' => $coach->id,
        ]);
    }

    public function test_callback_reuses_the_stored_refresh_token_for_the_same_google_account(): void
    {
        // Arrange

        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $credential = $coach->googleCredential()->create([
            'access_token' => 'old-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-A',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now->copy()->subDay(),
        ]);

        $state = 'test-oauth-state';
        $code = 'test-authorization-code';

        $tokens = [
            'access_token' => 'new-access-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'test-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);

        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('test-id-token')
            ->andReturn(['sub' => 'google-account-A']);

        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => $state,
                'code' => $code,
            ]));

        // Assert
        $response->assertRedirect(route('settings.availability.index'));
        $response->assertSessionMissing('google_calendar_oauth');

        $this->assertDatabaseHas('google_credentials', [
            'id' => $credential->id,
            'user_id' => $coach->id,
            'access_token' => 'new-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-A',
            'expires_at' => $now->copy()->addSeconds(3600)->toDateTimeString(),
            'calendar_id' => 'primary',
            'connected_at' => $now->toDateTimeString(),
        ]);
        $this->assertSame(1, $coach->googleCredential()->count());
    }

    public function test_callback_rejects_an_oauth_session_older_than_ten_minutes(): void
    {
        // Arrange

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $state = 'test-oauth-state';

        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldNotReceive('fetchAccessTokenWithAuthCode');
        $client->shouldNotReceive('verifyIdToken');
        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->copy()->subSeconds(601)->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => $state,
                'code' => 'test-authorization-code',
            ]));

        // Assert
        $response->assertForbidden();
        $response->assertSessionMissing('google_calendar_oauth');
        $this->assertDatabaseMissing('google_credentials', [
            'user_id' => $coach->id,
        ]);
    }

    public function test_callback_does_not_reuse_a_refresh_token_from_a_different_google_account(): void
    {
        // Arrange

        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect_uri' => 'http://localhost:8000/settings/google-calendar/callback',
        ]);

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $credential = $coach->googleCredential()->create([
            'access_token' => 'old-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-A',
            'expires_at' => $now->copy()->subHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now->copy()->subDay(),
        ]);

        $state = 'test-oauth-state';
        $code = 'test-authorization-code';
        $tokens = [
            'access_token' => 'another-account-access-token',
            'expires_in' => 3600,
            'scope' => Calendar::CALENDAR_FREEBUSY.' '.Calendar::CALENDAR_EVENTS,
            'id_token' => 'another-account-id-token',
        ];

        $client = Mockery::mock(Client::class)->makePartial();
        $client->shouldReceive('fetchAccessTokenWithAuthCode')
            ->once()
            ->with($code)
            ->andReturn($tokens);
        $client->shouldReceive('verifyIdToken')
            ->once()
            ->with('another-account-id-token')
            ->andReturn(['sub' => 'google-account-B']);
        $this->app->instance(Client::class, $client);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => $state,
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->get('/settings/google-calendar/callback?'.http_build_query([
                'state' => $state,
                'code' => $code,
            ]));

        // Assert
        $response->assertRedirect(route('settings.availability.index'));
        $response->assertSessionHas('error');
        $response->assertSessionMissing('google_calendar_oauth');
        $this->assertDatabaseHas('google_credentials', [
            'id' => $credential->id,
            'user_id' => $coach->id,
            'access_token' => 'old-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-A',
            'expires_at' => $now->copy()->subHour()->toDateTimeString(),
            'connected_at' => $now->copy()->subDay()->toDateTimeString(),
        ]);
        $this->assertDatabaseMissing('google_credentials', [
            'user_id' => $coach->id,
            'google_sub' => 'google-account-B',
        ]);
        $this->assertSame(1, $coach->googleCredential()->count());
    }

    public function test_coach_can_disconnect_google_calendar_and_delete_credentials(): void
    {
        // Arrange

        $now = now()->startOfSecond();
        $this->travelTo($now);

        $coach = User::factory()->coach()->inProgress()->create();
        $credential = $coach->googleCredential()->create([
            'access_token' => 'stored-access-token',
            'refresh_token' => 'stored-refresh-token',
            'google_sub' => 'google-account-A',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        $otherCoach = User::factory()->coach()->inProgress()->create();
        $otherCredential = $otherCoach->googleCredential()->create([
            'access_token' => 'other-access-token',
            'refresh_token' => 'other-refresh-token',
            'google_sub' => 'google-account-B',
            'expires_at' => $now->copy()->addHour(),
            'calendar_id' => 'primary',
            'connected_at' => $now,
        ]);

        // Act
        $response = $this->actingAs($coach)
            ->withSession([
                'google_calendar_oauth' => [
                    'state' => 'test-oauth-state',
                    'user_id' => $coach->id,
                    'created_at' => $now->timestamp,
                ],
            ])
            ->delete('/settings/google-calendar');

        // Assert
        $response->assertRedirect(route('settings.availability.index'));
        $response->assertSessionHas('success');
        $response->assertSessionMissing('google_calendar_oauth');
        $this->assertDatabaseMissing('google_credentials', [
            'id' => $credential->id,
        ]);
        $this->assertDatabaseHas('google_credentials', [
            'id' => $otherCredential->id,
            'user_id' => $otherCoach->id,
            'access_token' => 'other-access-token',
            'refresh_token' => 'other-refresh-token',
            'google_sub' => 'google-account-B',
        ]);

    }
}

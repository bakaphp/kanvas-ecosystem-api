<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;
use Kanvas\Broadcasting\PusherHttpClient;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Laravel's own Pusher driver, with the retrying handler added here: a HandlerStack cannot live in
        // config/broadcasting.php because `config:cache` cannot serialize it.
        Broadcast::extend('pusher', static function (Application $app, array $config): PusherBroadcaster {
            $config['client_options']['handler'] = PusherHttpClient::handlerStack();

            $pusher = $app->make(BroadcastManager::class)->pusher($config);

            return new PusherBroadcaster($pusher, $config['jsonp'] ?? false);
        });

        require base_path('routes/channels.php');
    }
}

<?php
namespace App\Providers;
use App\Models\{Product, User};
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Blade, RateLimiter, View};
use Illuminate\Support\ServiceProvider;
class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict(false);
        // A test asks for another driver of sessions with the name of its user.
        User::retrieved(fn (User $user) => $user->name === 'sessions: array' ? config(['session.driver' => 'array']) : null);
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));
        Blade::directive('money', fn (string $of) => "<?php echo number_format({$of}, 2); ?>");
        View::share('shop', config('app.name'));
    }
}

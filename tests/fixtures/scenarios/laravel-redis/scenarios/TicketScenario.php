<?php

namespace Scenarios;

use App\Http\Controllers\TicketController;
use App\Models\Show;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Seats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Invariant;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

/** Two buyers and one seat: the counter is read, and only then lowered. */
#[Scenario]
class TicketScenario
{
    protected const string ACTION = 'store';

    public function __construct(private TicketController $controller)
    {
    }

    public function setUp(Seats $seats): void
    {
        $owner = User::create(['email' => 'ana@example.com']);
        Show::create(['user_id' => $owner->id, 'title' => 'Hamlet']);
        $seats->open(1, 1);
    }

    #[Process(times: 2)]
    public function buy(): void
    {
        Auth::login(User::findOrFail(1));
        try {
            $this->controller->{static::ACTION}(new Request(), Show::findOrFail(1));
        } catch (HttpException) {
            // Sold out.
        }
    }

    #[Invariant]
    public function isNotOversold(): bool
    {
        return Ticket::count() <= 1;
    }

    #[AtEnd]
    public function isSold(): bool
    {
        return Ticket::count() === 1;
    }
}

/** Lowers first and looks at the result, which Redis does in one step. */
#[Scenario]
class TicketSafelyScenario extends TicketScenario
{
    protected const string ACTION = 'storeSafely';
}

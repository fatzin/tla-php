<?php

namespace Scenarios;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use TlaPhp\Php\Attribute\AtEnd;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;
use TlaPhp\Php\Model;
use TlaPhp\Php\Rows;

/** The controllers of an application with pages: a form to log in, a list, and a picture. */
final class PagesController
{
    public function login(Request $request): RedirectResponse
    {
        $known = $request->validate(['email' => 'required|email', 'password' => 'required']);
        if (!Auth::attempt($known, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'These credentials do not match.'])->onlyInput('email');
        }
        $request->session()->regenerate();

        return redirect()->intended(route('orders.index'));
    }

    public function index(): View
    {
        return view('orders.index', ['orders' => Order::where('user_id', Auth::id())->get()])->with('title', 'Orders');
    }

    public function photo(Request $request): RedirectResponse
    {
        $request->validate(['photo' => 'required|image|mimes:jpg,png|max:2048']);
        $old = $request->user()->remember_token;
        $request->user()->forceFill(['remember_token' => $request->file('photo')->store('photos', 'public')])->save();
        if ($old !== null) {
            Storage::disk('public')->delete($old);
        }

        return back()->with('status', 'Saved');
    }
}

#[Scenario]
final class LoginAndEdit
{
    public function setUp(): void
    {
        Rows::add(User::class, ['email' => 'ana@example.com', 'password' => \Illuminate\Support\Facades\Hash::make('secret')]);
    }

    #[Process]
    public function run(PagesController $pages): void
    {
        $wrong = $pages->login(Request::create('/login', 'POST', ['email' => 'ana@example.com', 'password' => 'no']));
        Model::record('seen', [$wrong->getTargetUrl(), session('errors')->first('email'), old('email'), old('password'), Auth::check()]);
        $nobody = $pages->login(Request::create('/login', 'POST', ['email' => 'bob@example.com', 'password' => 'secret']));
        Model::record('seen', [$nobody->getStatusCode(), Auth::validate(['email' => 'ana@example.com', 'password' => 'secret']), Auth::hasUser()]);
        $right = $pages->login(Request::create('/login', 'POST', ['email' => 'ana@example.com', 'password' => 'secret']));
        $page = $pages->index();
        Model::record('seen', [$right->getTargetUrl(), Auth::id(), $page->name(), $page->getData()['title'], count($page->getData()['orders'])]);
    }

    #[AtEnd]
    public function answersAsItShould(): bool
    {
        return Model::recorded('seen') === [
            ['http://localhost', 'These credentials do not match.', 'ana@example.com', null, false],
            [302, true, false],
            ['http://localhost/orders/index', 1, 'orders.index', 'Orders', 0],
        ];
    }
}

/** Both requests read the old picture before either writes the new one, so one of the files belongs to nobody. */
#[Scenario]
final class AvatarLeavesAFile
{
    public function setUp(): void
    {
        Rows::add(User::class);
    }

    #[Process(times: 2)]
    public function run(PagesController $pages): void
    {
        Auth::login(User::findOrFail(1));
        $pages->photo(Request::create('/photo', 'POST', [], [], ['photo' => UploadedFile::fake()->image('me.jpg')]));
    }

    #[AtEnd]
    public function noFileIsLeftOver(): bool
    {
        return count(Storage::disk('public')->allFiles('photos')) === 1;
    }
}

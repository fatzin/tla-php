<?php

namespace Scenarios;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use TlaPhp\Php\Attribute\Process;
use TlaPhp\Php\Attribute\Scenario;

// What an application with pages uses: sessions, redirects, views, forms with files. Each check runs in Laravel too; its answers are in
// answers/WebChecks.json. The address of a named route is not compared, as the stand-ins read no routes.

#[Scenario]
final class WebSession
{
    #[Process]
    public function run(): void
    {
        $session = session();
        session(['cart.items' => [1], 'name' => 'Ana', 'empty' => null]);
        $session->push('cart.items', 2);
        $seen = [
            'cart' => session('cart'),
            'default' => session('nobody', 'x'),
            'has' => [$session->has('name'), $session->has('empty'), $session->exists('empty'), $session->missing('nobody'), $session->has(['name', 'empty']), $session->has('cart.items')],
            'any' => $session->hasAny(['nobody', 'name']),
            'only' => $session->only(['name']),
            'except' => array_keys($session->except(['cart', '_token'])),
            'increment' => [$session->increment('n'), $session->increment('n', 4), $session->decrement('n')],
            'remember' => [$session->remember('r', fn () => 1), $session->remember('r', fn () => 2)],
            'pull' => [$session->pull('cart.items'), session('cart'), $session->pull('cart.items', 'gone')],
        ];
        $session->flash('status', 'saved');
        $session->now('hint', 'now');
        $seen['flash'] = [session('status'), session('hint'), session('_flash')];
        $session->reflash();
        $seen['reflash'] = session('_flash');
        $session->flashInput(['email' => 'a@b.c', 'user' => ['name' => 'Ana']]);
        $seen['old'] = [old('email'), old('user.name'), old('nobody', 'x'), $session->hasOldInput('email'), $session->hasOldInput('nobody'), $session->hasOldInput()];
        $token = csrf_token();
        $seen['token'] = [strlen($token), csrf_token() === $token, $session->token() === $token];
        $id = $session->getId();
        $session->regenerate();
        $seen['regenerate'] = [$session->getId() === $id, csrf_token() === $token, session('name')];
        $session->invalidate();
        $seen['invalidate'] = [session('name'), $session->all()];
        Session::put('a', 1);
        $seen['facade'] = [Session::get('a'), Session::forget('a'), Session::all()];
        H::answer($seen);
    }
}

#[Scenario]
final class WebRedirects
{
    #[Process]
    public function run(): void
    {
        app()->instance('request', $request = Request::create('/orders/5?tab=items', 'POST', ['email' => 'a@b.c', 'password' => 'secret', 'item' => ['n' => 1]]));
        $request->setLaravelSession(app('session.store'));
        $show = fn ($response) => [$response->getTargetUrl(), $response->getStatusCode(), $response->headers->get('Location')];
        $seen = [
            'to' => $show(redirect('/home')),
            'to an address' => $show(redirect()->to('https://example.com/a?b=c', 303)),
            'away' => $show(redirect()->away('https://example.com')),
            'back without a page before' => $show(back()),
            'back to a fallback' => $show(back(fallback: '/start')),
        ];
        session()->setPreviousUrl('http://localhost/before');
        $seen['back'] = $show(back());
        $seen['refresh'] = $show(redirect()->refresh());
        $seen['guest'] = [$show(redirect()->guest('/login')), session('url.intended')];
        $seen['intended'] = [$show(redirect()->intended('/home')), $show(redirect()->intended('/home'))];
        redirect('/home')->with('status', 'saved')->with(['a' => 1, 'b' => 2])->withNiceName('x');
        $seen['with'] = [session('status'), session('a'), session('b'), session('nice_name'), session('_flash.new')];
        back()->withInput();
        $seen['input'] = [old('email'), old('item.n')];
        back()->onlyInput('email');
        $seen['only input'] = session('_old_input');
        back()->exceptInput('password', 'item');
        $seen['except input'] = session('_old_input');
        back()->withErrors(['email' => 'Wrong'])->withErrors(['name' => ['A', 'B']], 'other');
        $errors = session('errors');
        $seen['errors'] = [$errors->any(), $errors->first('email'), $errors->has('name'), $errors->other->get('name'), count($errors), $errors->hasBag('other'), $errors->getBag('nobody')->any()];
        $seen['fragment'] = $show(redirect('/home#a')->withFragment('#b'));
        $seen['response'] = [$show(response()->redirectTo('/x')), redirect('/x')->isRedirect()];
        $seen['cookies'] = array_map(fn ($cookie) => [$cookie->getName(), $cookie->getValue(), $cookie->getMaxAge()], redirect('/x')->withCookie(cookie('seen', '1', 5))->headers->getCookies());
        $seen['urls'] = [url('/a/b', [1, 'x y']), url('a'), url('/'), url('https://x.example'), url('mailto:a@b.c'), url()->current(), url()->full(), asset('css/x.css')];
        H::answer($seen);
    }
}

#[Scenario]
final class WebResponses
{
    #[Process]
    public function run(): void
    {
        $response = response('text', 201, ['X-One' => '1'])->header('X-Two', '2')->withHeaders(['X-Three' => '3', 'x-one' => '4']);
        H::answer([
            'headers' => [$response->headers->get('x-one'), $response->headers->get('X-Two'), $response->headers->has('x-three'), $response->headers->get('nobody', 'none')],
            'without' => $response->withoutHeader('X-One')->headers->has('x-one'),
            'is' => [$response->isSuccessful(), $response->isOk(), $response->isRedirect(), response('', 404)->isNotFound(), response('', 403)->isForbidden()],
            'original' => [$response->getOriginalContent(), $response->getContent()],
            'encrypted' => [decrypt(encrypt(['a' => 1])), Crypt::decryptString(Crypt::encryptString('text')), decrypt(encrypt(null))],
            'not encrypted' => H::t(fn () => decrypt('text')),
        ]);
    }
}

#[Scenario]
final class WebFiles
{
    #[Process]
    public function run(): void
    {
        $photo = UploadedFile::fake()->create('My Photo.PNG', 50, 'image/png');
        $paper = UploadedFile::fake()->create('paper.pdf', 5, 'application/pdf');
        app()->instance('request', $request = Request::create('/files', 'POST', ['name' => 'Ana', 'empty' => ''], ['c' => 'cookie'], ['photo' => $photo, 'papers' => [$paper, $paper]]));
        $names = fn ($files) => array_map(fn ($file) => $file->getClientOriginalName(), $files);
        $disk = Storage::fake('public');
        $seen = [
            'has' => [$request->hasFile('photo'), $request->hasFile('papers'), $request->hasFile('name'), $request->hasFile('nobody'), $request->has('photo'), $request->filled('photo'), $request->has('papers.0')],
            'file' => [$request->file('photo')->getClientOriginalName(), $names($request->file('papers')), $request->file('papers.1')->getClientOriginalName(), $request->file('nobody'), array_keys($request->allFiles())],
            'all' => [array_keys($request->all()), $request->keys(), array_keys($request->only('photo', 'name')), array_keys($request->except('photo')), array_keys($request->input()), $request->photo->getClientOriginalName()],
            'cookie' => [$request->cookie('c'), $request->hasCookie('c'), $request->cookie('d', 'none')],
            'about' => [$photo->getSize(), $photo->getClientOriginalExtension(), $photo->getClientMimeType(), $photo->isValid(), $photo->getError()],
            'stored as' => [$photo->storeAs('photos', 'a.png', 'public'), $photo->storeAs('b.png', ['disk' => 'public']), $disk->exists('photos/a.png'), $disk->exists('b.png')],
            'put' => [$disk->putFileAs('papers', $paper, 'p.pdf'), $disk->allFiles()],
            'hashed' => [strlen($name = $paper->hashName('papers')), str_starts_with($name, 'papers/'), $paper->hashName('papers') === $name, $paper->store('papers', 'public') === $name, $disk->exists($name)],
        ];
        $rules = function (array $data, array $rules) {
            return Validator::make($data, $rules, ['file' => ':attribute file', 'image' => ':attribute image', 'mimes' => ':attribute mimes :values', 'extensions' => ':attribute extensions :values', 'max.file' => ':attribute max :max', 'min.file' => ':attribute min :min', 'size.file' => ':attribute size :size', 'between.file' => ':attribute between :min :max', 'max.string' => ':attribute text max :max', 'required' => ':attribute required'])->errors()->all();
        };
        $seen['valid'] = $rules($request->all(), ['photo' => 'required|file|mimes:jpg,png|max:50|min:50|size:50|between:1,60|mimetypes:image/png,image/gif', 'papers' => 'array|max:2', 'papers.*' => 'file|mimes:pdf|max:10']);
        $seen['invalid'] = $rules($request->all(), ['photo' => 'mimes:pdf|max:49|size:3|between:1,2', 'papers.*' => 'image|min:6', 'name' => 'file', 'nobody' => 'file', 'other' => 'required|image']);
        H::answer($seen);
    }
}

#[Scenario]
final class WebRequest
{
    #[Process]
    public function run(): void
    {
        app()->instance('request', $request = Request::create('/shop/orders/5?tab=items&x=1', 'PUT', ['name' => 'Ana', 'empty' => '', 'item' => ['n' => 1]], server: ['HTTP_USER_AGENT' => 'agent', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_AUTHORIZATION' => 'Bearer t']));
        H::answer([
            'address' => [$request->path(), $request->url(), $request->fullUrl(), $request->segments(), $request->segment(2), $request->segment(9, 'none')],
            'is' => [$request->is('shop/*'), $request->is('orders/*'), $request->is('a', 'shop/orders/5')],
            'headers' => [$request->userAgent(), $request->ajax(), $request->hasHeader('Authorization'), $request->hasHeader('X-No'), $request->bearerToken()],
            'has' => [$request->hasAny(['no', 'name']), $request->hasAny('no'), $request->anyFilled(['empty', 'name']), $request->anyFilled('empty'), $request->isNotFilled('empty'), $request->isNotFilled(['empty', 'name'])],
            'when' => [$request->whenHas('name', fn ($name) => "{$name}!"), $request->whenHas('no', fn () => 1, fn () => 'else'), $request->whenFilled('empty', fn () => 1, fn () => 'else'), $request->whenHas('no', fn () => 1) === $request],
            'merge' => [$request->mergeIfMissing(['name' => 'B', 'new' => 1])->input('name'), $request->input('new')],
            'keys' => $request->keys(),
            'only' => [$request->only('item.n', 'name'), $request->except('item.n', 'x')],
        ]);
    }
}

#[Scenario]
final class WebArrays
{
    #[Process]
    public function run(): void
    {
        $data = ['a' => ['b' => ['c' => 1, 'd' => 2], 'e' => []], 'f' => 3, 'g.h' => 4];
        $forget = function ($keys) use ($data) {
            Arr::forget($data, $keys);

            return $data;
        };
        $pulled = $data;
        $pushed = $data;
        H::answer([
            'forget' => [$forget('a.b.c'), $forget(['f', 'a.b']), $forget('g.h'), $forget('x.y'), $forget([]), $forget('a.b.x.y')],
            'except' => [Arr::except($data, 'a.b'), Arr::except($data, ['f', 'g.h'])],
            'pull' => [Arr::pull($pulled, 'a.b.c'), Arr::pull($pulled, 'no', 'x'), $pulled],
            'add' => [Arr::add($data, 'f', 9)['f'], Arr::add($data, 'a.z', 9)['a']['z']],
            'push' => [Arr::push($pushed, 'a.e', 1, 2)['e'] ?? null, $pushed['a']['e']],
            'dot' => [Arr::dot($data), Arr::dot($data, 'x.'), Arr::undot(['a.b' => 1, 'a.c' => 2, 'd' => 3])],
            'has' => [Arr::hasAny($data, ['no', 'a.b']), Arr::hasAny($data, 'no'), Arr::hasAll($data, ['f', 'a.b']), Arr::hasAll($data, ['f', 'no'])],
            'every' => [Arr::every([1, 2], fn ($n) => $n > 0), Arr::some([1, 2], fn ($n) => $n > 2)],
            'lists' => [Arr::divide(['a' => 1, 'b' => 2]), Arr::take([1, 2, 3], 2), Arr::take([1, 2, 3], -2), Arr::isList([1]), Arr::partition([1, 2, 3], fn ($n) => $n > 1), Arr::reject([1, 2, 3], fn ($n) => $n > 1)],
            'join' => [Arr::join(['a', 'b', 'c'], ', ', ' and '), Arr::join(['a'], ', ', ' and '), Arr::join([], ', ', ' and '), Arr::join(['a', 'b'], '-')],
            'keys' => [Arr::keyBy([['id' => 7, 'n' => 1]], 'id'), Arr::prependKeysWith(['a' => 1], 'x_'), Arr::mapWithKeys([['id' => 7, 'n' => 1]], fn ($item) => [$item['id'] => $item['n']]), Arr::map(['a' => 1], fn ($value, $key) => "{$key}{$value}")],
            'prepend' => [Arr::prepend([1, 2], 0), Arr::prepend(['a' => 1], 0, 'z')],
            'select' => Arr::select([['a' => 1, 'b' => 2], ['a' => 3, 'c' => 4]], ['a', 'c']),
            'sort' => [Arr::sort([3, 1, 2]), Arr::sortDesc([3, 1, 2])],
            'query' => Arr::query(['a' => 'x y', 'b' => [1, 2]]),
            'sole' => [Arr::sole([1, 2], fn ($n) => $n > 1), H::t(fn () => Arr::sole([1, 2])), H::t(fn () => Arr::sole([]))],
        ]);
    }
}

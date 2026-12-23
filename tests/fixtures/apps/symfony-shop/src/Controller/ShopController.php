<?php
namespace App\Controller;
use App\Entity\Purchase; use App\Entity\User; use App\Message\Fails; use App\Message\OrderPlaced;
use Doctrine\ORM\EntityManagerInterface; use Symfony\Bundle\FrameworkBundle\Controller\AbstractController; use Symfony\Component\Form\Extension\Core\Type\EmailType; use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, RequestStack, Response}; use Symfony\Component\Lock\LockFactory; use Symfony\Component\Messenger\MessageBusInterface; use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route; use Symfony\Component\Security\Http\Authentication\AuthenticationUtils; use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\DependencyInjection\Attribute\{Autowire, Target}; use Symfony\Contracts\Cache\{CacheInterface, ItemInterface, TagAwareCacheInterface}; use Symfony\Contracts\HttpClient\HttpClientInterface;
final class ShopController extends AbstractController
{
    #[Route('/login', name: 'login', methods: ['GET', 'POST'])] public function login(AuthenticationUtils $a): Response { return $this->render('login.html.twig', ['error' => $a->getLastAuthenticationError()?->getMessageKey(), 'last' => $a->getLastUsername()]); }
    #[Route('/me', methods: ['GET'])] public function me(Request $r): JsonResponse { $n = $r->getSession()->get('visits', 0) + 1; $r->getSession()->set('visits', $n); return $this->json(['who' => $this->getUser()->getUserIdentifier(), 'visits' => $n]); }
    #[Route('/count', methods: ['GET'])] public function count(Request $r): JsonResponse { $n = $r->getSession()->get('n', 0) + 1; $r->getSession()->set('n', $n); return $this->json($n); }
    #[Route('/flash', methods: ['GET'])] public function flash(Request $r): Response { if ($r->query->has('add')) { $this->addFlash('info', 'Saved <b>'); return $this->redirect('/flash'); } return $this->render('flash.html.twig'); }
    #[Route('/orders', methods: ['POST'])] public function order(Request $r, EntityManagerInterface $em, MessageBusInterface $bus): JsonResponse
    {
        $data = $r->toArray(); $o = new Purchase(); $o->email = $data['email']; $o->amount = $data['amount']; $em->persist($o); $em->flush();
        $bus->dispatch(($data['fails'] ?? false) ? new Fails($o->id) : new OrderPlaced($o->id)); return $this->json(['id' => $o->id], 202);
    }
    #[Route('/orders/{id}/rate', methods: ['POST'])] public function rate(Purchase $o, EntityManagerInterface $em, #[Target('rates.client')] HttpClientInterface $rates, Request $r): JsonResponse
    {
        try { $o->rate = $rates->request('GET', '/rate', ['query' => ['of' => $r->query->get('of', 'eur')], 'headers' => ['X-Key' => 'k']])->toArray()['rate']; }
        catch (\Symfony\Contracts\HttpClient\Exception\ExceptionInterface $e) { return $this->json(['error' => (new \ReflectionClass($e))->getShortName(), 'code' => $e->getCode()], 502); }
        $em->flush(); return $this->json(['rate' => $o->rate]);
    }
    #[Route('/locked/{id}', methods: ['POST'])] public function locked(int $id, LockFactory $locks, EntityManagerInterface $em): JsonResponse
    {
        $lock = $locks->createLock("order-$id"); if (!$lock->acquire()) { return $this->json(['error' => 'busy'], 423); }
        try { $o = $em->find(Purchase::class, $id) ?? throw $this->createNotFoundException('No order'); $o->amount++; $em->flush(); $other = $locks->createLock("order-$id")->acquire(); } finally { $lock->release(); }
        return $this->json(['amount' => $o->amount, 'other' => $other, 'again' => $locks->createLock("order-$id")->acquire()]);
    }
    #[Route('/total', methods: ['GET'])] public function total(#[Target('shop.cache')] CacheInterface $cache, EntityManagerInterface $em): JsonResponse
    { return $this->json($cache->get('total', function (ItemInterface $i) use ($em) { $i->expiresAfter(60); return (int) $em->createQuery('SELECT SUM(p.amount) FROM App\Entity\Purchase p')->getSingleScalarResult(); })); }
    #[Route('/coupon', methods: ['POST'])] public function coupon(#[Target('coupon.limiter')] RateLimiterFactoryInterface $coupon): JsonResponse { $l = $coupon->create('all')->consume(); return $this->json(['ok' => $l->isAccepted(), 'left' => $l->getRemainingTokens()], $l->isAccepted() ? 200 : 429); }
    #[Route('/form', methods: ['GET', 'POST'])] public function form(Request $r, EntityManagerInterface $em): Response
    {
        $o = new Purchase(); $f = $this->createFormBuilder($o)->add('email', EmailType::class, ['constraints' => [new Assert\NotBlank(), new Assert\Email()]])->add('amount', IntegerType::class, ['constraints' => [new Assert\Positive()]])->getForm(); $f->handleRequest($r);
        if ($f->isSubmitted() && $f->isValid()) { $em->persist($o); $em->flush(); return $this->redirectToRoute('login'); }
        return $this->render('form.html.twig', ['form' => $f]);
    }
    #[Route('/upload', methods: ['POST'])] public function upload(Request $r): JsonResponse { file_put_contents($this->getParameter('kernel.project_dir') . '/var/data-' . $r->query->get('n') . '.txt', $r->getContent()); return $this->json(['size' => filesize($this->getParameter('kernel.project_dir') . '/var/data-' . $r->query->get('n') . '.txt')]); }
    #[Route('/tags/{pool}', methods: ['GET', 'DELETE'])] public function tags(string $pool, Request $r, #[Autowire(service: 'app.tags')] TagAwareCacheInterface $tagged, #[Target('wrapped.cache')] TagAwareCacheInterface $wrapped, EntityManagerInterface $em): JsonResponse
    {
        $cache = $pool === 'tagged' ? $tagged : $wrapped;
        if ($r->isMethod('DELETE')) { return $this->json($cache->invalidateTags([$r->query->get('tag', 'orders')])); }
        $read = static fn (string $key, array $tags): int => $cache->get($key, static function (ItemInterface $i) use ($em, $tags): int { $i->tag($tags); return (int) $em->createQuery('SELECT COUNT(p.id) FROM App\Entity\Purchase p')->getSingleScalarResult(); });
        return $this->json([$read('all', ['orders', 'all']), $read('other', ['other'])]);
    }
}

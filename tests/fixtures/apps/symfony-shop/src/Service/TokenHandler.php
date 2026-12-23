<?php
namespace App\Service;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
final class TokenHandler implements AccessTokenHandlerInterface { public function getUserBadgeFrom(string $accessToken): UserBadge { return new UserBadge($accessToken); } }

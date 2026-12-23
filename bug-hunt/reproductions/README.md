# The findings, reproduced on the real frameworks

These scripts run Laravel 13.48.0 and Symfony 8.2 (with MySQL 8.4 and Redis 7 where they matter)
and show each finding of the [table](../README.md) happen, next to a *control*: the same steps
without the one thing that is to blame, where all goes well. The results were the same at the
commits that were hunted. Where two processes are needed, they are fibers that take turns in the
order of the counterexample, so it happens every time and not once in a million.

```bash
mkdir laravel && composer require --working-dir=laravel laravel/framework:13.48.0 predis/predis
mkdir symfony && composer require --working-dir=symfony symfony/messenger:8.2.* symfony/doctrine-messenger:8.2.* \
    symfony/cache:8.2.* symfony/lock:8.2.* symfony/semaphore:8.2.* symfony/stopwatch:8.2.* predis/predis
docker run -d --rm -p 6379:6379 redis:7-alpine
docker run -d --rm -p 3306:3306 -e MYSQL_ALLOW_EMPTY_PASSWORD=1 -e MYSQL_DATABASE=test mysql:8

php laravel.php          # or: php laravel.php L5
php symfony.php          # or: php symfony.php S3
php laravel-mysql.php
```

**Redis is flushed**, so point `REDIS_HOST` and `MYSQL_HOST` at servers that hold nothing.
`LARAVEL_SOURCE` and `SYMFONY_SOURCE` name a clone of a framework to use instead of the installed one.

[results.txt](results.txt) is what they printed.

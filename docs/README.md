# Documentation

**Start here**

- [Getting started](getting-started.md): install it, find a method to check, run a first scenario and fix a bug
- [Checking a route](routes.md): two requests to one route, through the whole application
- [Common bugs](common-bugs.md): fourteen patterns, each with a scenario that shows it and a fix that passes
- [Reading a counterexample](reading-a-counterexample.md): from the report to the line to change
- [Troubleshooting](troubleshooting.md): what each message means, and what to do

**Reference**

- [Scenarios](scenarios.md): processes, properties, rows, services, fakes, crashes, time
- [The database](database.md): what the model does as MySQL and as PostgreSQL, and what it leaves out
- [Queues, locks and caches](queues-locks-caches.md)
- [Checking one class](classes.md) without a scenario
- [Command line](cli.md): commands, options and exit codes
- [Continuous integration](ci.md)
- [Using it from PHP](api.md): run a check from an editor, a bot or a test, and get the report as an object
- [How far to trust it](accuracy.md): what was compared with real databases and frameworks, and what differs

**Frameworks**

- [Laravel](frameworks/laravel.md)
- [Symfony and Doctrine](frameworks/symfony.md)
- [CodeIgniter 4](frameworks/codeigniter.md)
- [CakePHP 5](frameworks/cakephp.md)
- [Yii 2 and Yii 3](frameworks/yii.md)
- [Laminas and Slim](frameworks/laminas-slim.md)
- [Plain PHP with PDO](frameworks/plain-php.md)

**For coding agents**

- [Guide for agents](agents.md): when to write a scenario, how to write a good one, what to say about the result
- [llms.txt](../llms.txt): all of the above in one page, small enough for a context window
- [skills/tla-php](../skills/tla-php/SKILL.md): a skill to install with `tla skill`

**TLA+ itself**

- [Specifications](tla-plus.md): `tla check`, `tla eval` and `tla parse`, how close they are to TLC, and how fast
- [Proofs](proofs.md): `tla prove`

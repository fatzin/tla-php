<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/** Tables of the further checks (not of the fixture). */
class CreateExtras extends BaseMigration
{
    public function change(): void
    {
        $this->table('authors')
            ->addColumn('name', 'string', ['limit' => 50])
            ->create();

        $this->table('articles')
            ->addColumn('title', 'string', ['limit' => 100])
            ->addColumn('body', 'text', ['null' => true])
            ->addColumn('views', 'integer', ['default' => 0])
            ->addColumn('published', 'boolean', ['default' => false])
            ->addColumn('score', 'decimal', ['precision' => 5, 'scale' => 2, 'null' => true])
            ->addColumn('meta', 'json', ['null' => true])
            ->addColumn('published_at', 'datetime', ['null' => true])
            ->addColumn('author_id', 'integer', ['null' => true])
            ->addColumn('created', 'datetime', ['null' => true])
            ->addColumn('modified', 'datetime', ['null' => true])
            ->create();

        $this->table('comments')
            ->addColumn('article_id', 'integer')
            ->addColumn('body', 'string', ['limit' => 100])
            ->create();

        $this->table('notes')
            ->addColumn('text', 'string', ['limit' => 100])
            ->create();
    }
}

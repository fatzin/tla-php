<?php

use Illuminate\Database\Eloquent\Model as Eloquent;
use TlaPhp\Php\Attribute\{Process, Scenario};
use TlaPhp\Php\Model;

final class Video extends Eloquent
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Player
{
    public function watch(int $id): void
    {
        $video = Video::findOrFail($id);
        $video->views = $video->views + 1;
        $video->save();
    }
}

// No rule here: two at once must end as if one came after the other.
#[Scenario]
final class ViewsScenario
{
    public function setUp(): void
    {
        Model::table('videos', ['id' => 'integer', 'views' => 'integer']);
        Video::create(['views' => 0]);
    }

    #[Process(times: 2)]
    public function watch(Player $player): void
    {
        $player->watch(1);
    }
}

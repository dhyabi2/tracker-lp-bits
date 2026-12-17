<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Poll;
use App\Support\Time;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Poll
 */
class PollResource extends JsonResource
{
    /** @var bool */
    public $preserveKeys = true;

    /**
     * Transform the resource into an array.
     *
     * @param  mixed  $request
     * @return array<int|string, mixed>
     */
    public function toArray($request): array
    {
        $out = [
            'id' => $this->id,
            'added' => Time::formatDateTime($this->added),
            'question' => $this->question,
            'answers_count' => $this->answers_count,
            'options' => $this->options,
            // Audit P3: positions in `options` are compressed; these
            // pairs carry the original column index a vote must use.
            'options_indexed' => $this->options_with_index,
        ];

        return $out;
    }
}

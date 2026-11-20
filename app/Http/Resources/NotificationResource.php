<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->data['title'] ?? '通知',
            'message' => $this->data['message'] ?? '',
            'created_at' => $this->created_at->copy()
                ->setTimezone('Asia/Tokyo')
                ->toIso8601String(),
            'read_at' => $this->formatReadAt(),
        ];
    }

    private function formatReadAt()
    {
        if ($this->read_at !== null) {
            return $this->read_at->format('Y-m-d H:i:s');
        }

        return null;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ChatController extends Controller
{
    private const CONTACT_FIELDS = ['id', 'first_name', 'last_name', 'profile_picture'];
    private const PAGE_SIZE = 50;

    public function contacts(Request $request)
    {
        $validated = $request->validate(['q' => 'required|string|min:2|max:80']);
        $query = $this->teammates((int) $request->user()->id);

        foreach (preg_split('/\s+/u', trim($validated['q']), -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
            $query->where(fn (Builder $names) => $names
                ->whereRaw("lower(first_name) like ? escape '!'", [$like])
                ->orWhereRaw("lower(last_name) like ? escape '!'", [$like]));
        }

        return response()->json(['users' => $query->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->limit(20)->get(self::CONTACT_FIELDS)]);
    }

    private function teammates(int $userId): Builder
    {
        $memberOf = DB::table('team_members')->select('team_id')->where('user_id', $userId);
        $teams = DB::table('teams')->select('id')->where(function ($query) use ($memberOf, $userId) {
            $query->where('created_by', $userId)->orWhereIn('id', $memberOf);
        });

        return User::query()->whereKeyNot($userId)->where(function (Builder $query) use ($teams) {
            $query->whereIn('id', DB::table('team_members')->select('user_id')->whereIn('team_id', $teams))
                ->orWhereIn('id', DB::table('teams')->select('created_by')->whereIn('id', $teams));
        });
    }

    public function dm(Request $request)
    {
        $data = $request->validate(['user_id' => 'required|integer|min:1']);
        $me = (int) $request->user()->id;
        $other = (int) $data['user_id'];

        if ($me === $other) {
            throw ValidationException::withMessages(['user_id' => 'You cannot chat with yourself.']);
        }

        [$conversation, $created] = DB::transaction(function () use ($me, $other) {
            // Lock in a stable order so simultaneous requests for the same pair cannot create two DMs.
            User::query()->whereKey([$me, $other])->orderBy('id')->lockForUpdate()->get(['id']);

            $existing = Conversation::query()->where('type', 'dm')
                ->whereHas('participants', fn ($q) => $q->where('user_id', $me))
                ->whereHas('participants', fn ($q) => $q->where('user_id', $other))
                ->has('participants', '=', 2)->oldest('id')->first();

            if ($existing) {
                return [$existing, false];
            }

            if (!$this->teammates($me)->whereKey($other)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Choose someone from one of your teams.']);
            }

            $conversation = Conversation::create(['type' => 'dm']);
            $conversation->participants()->createMany([['user_id' => $me], ['user_id' => $other]]);
            return [$conversation, true];
        }, 3);

        return response()->json(['conversation_id' => $conversation->id], $created ? 201 : 200);
    }

    public function group(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:80',
            'user_ids' => 'required|array|min:2|max:12',
            'user_ids.*' => 'required|integer|min:1|distinct',
        ]);
        $me = (int) $request->user()->id;
        $ids = array_map('intval', $data['user_ids']);

        if ($this->teammates($me)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['user_ids' => 'Choose members of your teams.']);
        }

        $chat = DB::transaction(function () use ($me, $ids, $data) {
            $conversation = Conversation::create(['type' => 'group', 'title' => $data['title']]);
            $conversation->participants()->createMany(array_map(fn ($id) => ['user_id' => $id], [$me, ...$ids]));
            return $conversation;
        });

        return response()->json(['conversation_id' => $chat->id], 201);
    }

    public function conversations(Request $request)
    {
        $request->validate(['page' => 'sometimes|integer|min:1']);
        $me = (int) $request->user()->id;
        $recent = Conversation::query()
            ->whereHas('participants', fn ($q) => $q->where('user_id', $me))
            ->with(['participants.user:id,first_name,last_name,profile_picture', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->where('sender_id', '!=', $me)
                ->where('id', '>', DB::table('conversation_participants')
                    ->selectRaw('coalesce(last_read_message_id, 0)')
                    ->whereColumn('conversation_id', 'conversations.id')->where('user_id', $me)->limit(1))])
            ->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(30, ['*'], 'page', $request->integer('page', 1));

        $unreadConversationIds = DB::table('messages as m')
            ->join('conversation_participants as p', 'p.conversation_id', '=', 'm.conversation_id')
            ->where('p.user_id', $me)
            ->where('m.sender_id', '!=', $me)
            ->whereRaw('m.id > coalesce(p.last_read_message_id, 0)')
            ->distinct()
            ->pluck('m.conversation_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        return response()->json([
            'unread_conversation_ids' => $unreadConversationIds,
            'conversations' => $recent->getCollection()->map(function (Conversation $chat) use ($me) {
                $other = $chat->type === 'dm'
                    ? $chat->participants->first(fn ($p) => (int) $p->user_id !== $me)?->user
                    : null;
                return [
                    'id' => $chat->id,
                    'type' => $chat->type,
                    'title' => $chat->title,
                    'other_user' => $other,
                    'unread_count' => $chat->unread_count,
                    'last_message' => $chat->latestMessage ? $this->payload($chat->latestMessage) : null,
                    'updated_at' => $chat->updated_at,
                ];
            }),
            'has_more' => $recent->hasMorePages(),
            'has_unread' => DB::table('messages as m')->join('conversation_participants as p', 'p.conversation_id', '=', 'm.conversation_id')
                ->where('p.user_id', $me)->where('m.sender_id', '!=', $me)
                ->whereRaw('m.id > coalesce(p.last_read_message_id, 0)')->exists(),
        ]);
    }

    public function messages(Request $request, int $conversation_id)
    {
        $chat = $this->participatingChat($request, $conversation_id);
        $me = (int) $request->user()->id;
        $data = $request->validate([
            'before_id' => 'sometimes|integer|min:1|prohibits:after_id',
            'after_id' => 'sometimes|integer|min:1|prohibits:before_id',
        ]);
        $query = $chat->messages()->with('sender:id,first_name,last_name');
        if (isset($data['after_id'])) {
            $query->where('id', '>', $data['after_id'])->orderBy('id');
        } else {
            if (isset($data['before_id'])) {
                $query->where('id', '<', $data['before_id']);
            }
            $query->orderByDesc('id');
        }

        $rows = $query->limit(self::PAGE_SIZE + 1)->get();
        $messages = $rows->take(self::PAGE_SIZE)->sortBy('id')->values();
        if ($chat->type === 'dm') {
            $this->markDelivered($chat, $me, $messages);
        }

        $receipts = $chat->type === 'dm' ? $chat->messages()->where('sender_id', $me)->latest('id')
            ->limit(self::PAGE_SIZE)->get(['id', 'delivered_at', 'seen_at']) : [];

        return response()->json([
            'messages' => $messages->map(fn (Message $m) => $this->payload($m)),
            'receipts' => $receipts,
            'has_more' => $rows->count() > self::PAGE_SIZE,
        ]);
    }

    private function markDelivered(Conversation $chat, int $me, Collection $messages): void
    {
        $incoming = $messages->filter(fn ($m) => (int) $m->sender_id !== $me && !$m->delivered_at);
        if ($incoming->isEmpty()) {
            return;
        }
        $now = now();
        $chat->messages()->whereKey($incoming->modelKeys())->whereNull('delivered_at')->update(['delivered_at' => $now]);
        $incoming->each(fn ($m) => $m->delivered_at = $now);
    }

    public function send(Request $request, int $conversation_id)
    {
        $chat = $this->participatingChat($request, $conversation_id);
        $data = $request->validate([
            'body' => 'nullable|string|max:2000|required_without:image',
            'image' => 'nullable|file|mimes:jpeg,png,webp,gif|max:4096',
        ]);
        $body = trim($data['body'] ?? '');
        $image = $request->file('image');
        if ($body === '' && !$image) {
            throw ValidationException::withMessages(['body' => 'Enter a message or attach an image.']);
        }

        $path = null;
        try {
            if ($image) {
                $path = $image->store('chat/'.$chat->id, 'local');
                abort_if(!$path, 500, 'Unable to save the image.');
            }
            $message = DB::transaction(function () use ($chat, $request, $body, $path) {
                $msg = $chat->messages()->create([
                    'sender_id' => $request->user()->id,
                    'body' => $body,
                    'image_path' => $path,
                ]);
                $chat->touch();
                return $msg;
            });
        } catch (\Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return response()->json(['message' => $this->payload($message)], 201);
    }

    public function seen(Request $request, int $conversation_id)
    {
        $chat = $this->participatingChat($request, $conversation_id);
        $me = (int) $request->user()->id;
        $data = $request->validate(['through_id' => 'required|integer|min:1']);
        $through = (int) $data['through_id'];
        abort_unless($chat->messages()->whereKey($through)->exists(), 422, 'Invalid message cursor.');

        DB::transaction(function () use ($chat, $me, $through) {
            $now = now();
            ConversationParticipant::query()->where('conversation_id', $chat->id)->where('user_id', $me)
                ->where(fn ($q) => $q->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $through))
                ->update(['last_read_message_id' => $through, 'last_read_at' => $now]);

            if ($chat->type === 'dm') {
                $incoming = $chat->messages()->where('sender_id', '!=', $me)->where('id', '<=', $through);
                (clone $incoming)->whereNull('delivered_at')->update(['delivered_at' => $now]);
                $incoming->whereNull('seen_at')->update(['seen_at' => $now]);
            }
        });

        return response()->json(['ok' => true]);
    }

    public function image(Request $request, int $conversation_id, int $message_id)
    {
        $chat = $this->participatingChat($request, $conversation_id);
        $message = $chat->messages()->findOrFail($message_id);
        $disk = Storage::disk('local');
        abort_unless($message->image_path && $disk->exists($message->image_path), 404);

        return $disk->response($message->image_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function participatingChat(Request $request, int $id): Conversation
    {
        return Conversation::query()->whereKey($id)
            ->whereHas('participants', fn ($q) => $q->where('user_id', $request->user()->id))
            ->firstOrFail();
    }

    private function payload(Message $m): array
    {
        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender_id' => $m->sender_id,
            'body' => $m->body,
            'sender_name' => $m->relationLoaded('sender') && $m->sender
                ? trim($m->sender->first_name.' '.$m->sender->last_name) : null,
            'has_image' => (bool) $m->image_path,
            'created_at' => $m->created_at,
            'delivered_at' => $m->delivered_at,
            'seen_at' => $m->seen_at,
        ];
    }
}

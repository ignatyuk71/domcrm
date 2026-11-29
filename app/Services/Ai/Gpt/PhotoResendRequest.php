<?php

namespace App\Services\Ai\Gpt;

use App\Models\{AiPhoto, InboxConversation, InboxMessage};

/** Розпізнає самостійне прохання повторити вже надіслане фото галереї. */
final class PhotoResendRequest
{
    private const RECENT_MESSAGES = 20;

    private const RECENT_DAYS = 7;

    private const REPEAT = 'ще раз(?:ок)?|ещ[её] раз(?:ок)?|повторно|знову|снова|заново|повторіть|повтори|повторите';

    private const ACTION = 'надішліть|надішли|надіслати|відправте|відправ|відправити|перешліть|перешли|переслати'
        .'|покажіть|покажи|покажите|показати|показать|скиньте|скинь|скинути|скинуть|киньте|кинь|кинути|кинуть'
        .'|пошліть|пошлите|пошли|послать|вишліть|вишли|вислати|вышлите|вышли|выслать|пришлите|пришли|прислать'
        .'|отправьте|отправь|отправить';

    public function __construct(private CatalogReader $catalog) {}

    public function photos(InboxConversation $conversation, InboxMessage $message): array
    {
        $reset = (int) $conversation->ai_context_after_id;
        if ((int) $message->inbox_conversation_id !== (int) $conversation->id
            || $message->direction !== 'in' || $message->sender !== 'contact'
            || $message->id <= $reset || ! empty($message->attachments)) {
            return [];
        }

        $context = $message->context ?? [];
        $mid = ($context['type'] ?? null) === 'reply' ? ($context['mid'] ?? null) : ($context['reply_to']['mid'] ?? null);
        $quoted = is_string($mid) && $mid !== '';
        if ($context !== [] && ! $quoted) {
            return [];
        }

        $kind = $this->requestedKind((string) $message->text, $quoted);
        if ($kind === null) {
            return [];
        }

        $history = $conversation->messages()->where('id', '>', $reset)->where('id', '<', $message->id);
        if ($quoted) {
            $original = $history->where('direction', 'out')->whereIn('sender', ['ai', 'agent'])
                ->where('external_message_id', $mid)->first();

            return $original ? $this->resolve($this->images($original), $kind) : [];
        }

        $cutoff = ($message->sent_at ?? $message->created_at ?? now())->copy()->subDays(self::RECENT_DAYS);
        $recent = $history->latest('id')->limit(self::RECENT_MESSAGES)->get();
        $attachments = [];
        $hasAnswer = false;
        foreach ($recent as $previous) {
            if (($previous->sent_at ?? $previous->created_at)?->lt($cutoff)) {
                continue;
            }
            if ($previous->direction === 'in') {
                if ($attachments !== [] || ($kind === 'implicit' && $hasAnswer)) {
                    break;
                }
                continue;
            }
            if ($previous->direction === 'out' && in_array($previous->sender, ['ai', 'agent'], true)) {
                $hasAnswer = true;
                array_push($attachments, ...$this->images($previous));
            }
        }

        return $this->resolve($attachments, $kind);
    }

    private function requestedKind(string $text, bool $quoted): ?string
    {
        // Нормалізуємо тільки ввічливість і пунктуацію. Інші слова відсіюють змішаний намір.
        if (mb_strlen($text) > 180) {
            return null;
        }
        $text = trim(preg_replace('/[\p{P}\s🙏🙂😊]+/u', ' ', mb_strtolower($text)) ?? '');
        $repeat = '/(?<!\p{L})(?:'.self::REPEAT.')(?!\p{L})/u';
        if (! preg_match($repeat, $text)) {
            return null;
        }

        $action = '/(?<!\p{L})(?:'.self::ACTION.'|повторіть|повтори|повторите)(?!\p{L})/u';
        $hasAction = (bool) preg_match($action, $text);
        $courtesy = '/(?<!\p{L})(?:будь ласка|пожалуйста|чи можна|чи можете|можна|можно|можете|будь добрі|будьте добры'
            .'|добре|гаразд|хорошо|мені|мне|ви|вы|це саме|саме це|те саме|ото саме|це|те|это же|то же самое|это|ту же'
            .'|його|її|его|е[её])(?!\p{L})/u';
        $target = trim(preg_replace('/\h+/u', ' ', preg_replace([$repeat, $action, $courtesy], ' ', $text) ?? '') ?? '');

        return match ($target) {
            '' => $quoted || $hasAction ? 'implicit' : null,
            'фото', 'фотку', 'фотографію', 'фотографию', 'картинку', 'зображення', 'изображение' => 'image',
            'колаж', 'коллаж' => 'collage',
            'фото замірів', 'фото вимірів', 'фото з замірами', 'фото із замірами', 'фото з розмірами',
            'фото замеров', 'фото с замерами', 'фото с размерами', 'розмірну сітку', 'розмірна сітка', 'размерную сетку' => 'size_guide',
            default => null,
        };
    }

    private function images(InboxMessage $message): array
    {
        return array_values(array_filter($message->attachments ?? [], static function ($attachment): bool {
            $type = $attachment['type'] ?? null;

            return is_string($type) && ($type === 'image' || str_starts_with($type, 'image/'));
        }));
    }

    private function resolve(array $attachments, string $kind): array
    {
        $ids = $paths = [];
        $unresolved = false;
        $base = rtrim((string) config('app.url'), '/').'/';
        foreach ($attachments as $attachment) {
            $id = $attachment['ai_photo_id'] ?? null;
            if (is_int($id) && $id > 0) {
                $ids[] = $id;
                continue;
            }
            $url = $attachment['url'] ?? null;
            $path = is_string($url) && str_starts_with($url, $base.'ai-gallery/')
                ? parse_url(substr($url, strlen($base)), PHP_URL_PATH)
                : null;
            if (is_string($path)) {
                $paths[] = $path;
            } else {
                $unresolved = true;
            }
        }
        if ($paths !== []) {
            $paths = array_unique($paths);
            $resolved = AiPhoto::query()->whereIn('path', $paths)->pluck('id', 'path')->all();
            $unresolved = $unresolved || count($resolved) !== count($paths);
            array_push($ids, ...array_values($resolved));
        }

        $ids = array_values(array_unique($ids));
        $generic = in_array($kind, ['implicit', 'image'], true);
        if ($ids === [] || ($generic && ($unresolved || count($ids) !== 1))) {
            return [];
        }
        $photos = array_values(array_filter($this->catalog->photos($ids), fn (array $photo) => $generic || $photo['kind'] === $kind));

        return count($photos) === 1 ? $photos : [];
    }
}

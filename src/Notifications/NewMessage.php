<?php

namespace Mmedia\LeChat\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Minishlink\WebPush\Encryption;
use Mmedia\LeChat\Features;
use Mmedia\LeChat\Models\ChatMessage;
use Mmedia\LeChat\Models\ChatParticipant;
use Mmedia\LeChat\Support\BroadcastPayload;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

class NewMessage extends Notification implements ShouldQueue
{
    use Queueable;

    /** The message that was created */
    public ChatMessage $message;

    /** The participant that we are notifying */
    public ChatParticipant $participant;

    /**
     * Create a new notification instance.
     */
    public function __construct(ChatMessage $message, ChatParticipant $participant)
    {
        $this->message = $message;
        // Load chatroom so is_connected doesnt throw lazy-loading violations
        $participant->loadMissing('chatroom');

        $this->participant = $participant;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['broadcast'];

        $connected = false;

        // Check if notifiable has ConnectsToBroadcast trait
        if (method_exists($notifiable, 'isConnectedViaSockets')) {
            $connected = $notifiable->is_connected;
        } else {
            $connected = $this->participant->is_connected;
        }

        if (! $connected) {
            // Check if the WebPush channel class exists before adding it.
            // Use the fully qualified class name as a string.
            if (class_exists(WebPushChannel::class)) {
                // You can also add a check to see if the notifiable model
                // has the necessary 'routeNotificationForWebPush' method.
                if (method_exists($notifiable, 'routeNotificationForWebPush')) {
                    $via[] = WebPushChannel::class;
                }
            }
        }

        return $via;
    }

    /**
     * Get the web push representation of the notification.
     *
     * This method will only be called by Laravel if the WebPushChannel
     * was added in the via() method.
     *
     * @param  mixed  $notifiable
     * @param  mixed  $notification
     * @return mixed
     */
    public function toWebPush($notifiable, $notification)
    {
        // Now, instantiate the WebPushMessage using its fully qualified name
        $webPushMessageClass = WebPushMessage::class;

        $body = $this->preview();

        $push = (new $webPushMessageClass)
            // The title is the name of the sender
            ->title(($this->message->sender->display_name ?? 'System').' in '.($this->message->chatroom->name ?? 'Chat'))
            // The icon can be a URL to an image or a path to an asset
            ->icon($this->message->sender->avatar_url ?? (config('app.url').'/icon.png'))
            // The body is the message content
            ->body($body)
            // The action is a button that the user can click
            ->action('Open Chat', 'view_chat')
            ->lang('en');

        // The channel sends the message JSON-encoded, and web push refuses payloads over MAX_PAYLOAD_LENGTH bytes.
        // JSON escapes each non-ASCII character to six or more bytes, so keep the characters that fit by their
        // encoded size.
        if (strlen(json_encode($push->toArray(), JSON_THROW_ON_ERROR)) > Encryption::MAX_PAYLOAD_LENGTH) {
            $budget = Encryption::MAX_PAYLOAD_LENGTH - strlen(json_encode($push->body('…')->toArray(), JSON_THROW_ON_ERROR));
            $kept = '';

            foreach (mb_str_split($body) as $character) {
                // Minus the two quotes json_encode() puts around a string
                $budget -= strlen(json_encode($character, JSON_THROW_ON_ERROR)) - 2;

                if ($budget < 0) {
                    break;
                }

                $kept .= $character;
            }

            $push->body($kept.'…');
        }

        return $push;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $senderName = $this->message->sender->display_name ?? 'Unknown Sender';

        return (new MailMessage)
            ->subject($senderName.' Sent You a New Message')
            ->greeting($this->participant->display_name.', you got a new message!')
            ->line($senderName.': '.$this->preview())
            ->action('Open Chat', url('/chatrooms/'.$this->message->chatroom_id))
            ->line('Thank you for using our application!');
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'message' => $this->preview(),
            'chatroom_id' => $this->message->chatroom_id,
            'sender_id' => $this->message->sender_id,
            'created_at' => $this->message->created_at,
            'display_name' => $this->message->sender->display_name ?? 'System',
        ];
    }

    /**
     * Get the type of the notification being broadcast.
     */
    public function broadcastType(): string
    {
        return $this->message->chatroom->broadcastChannel().'.message';
    }

    /**
     * Get the broadcastable representation of the notification.
     */
    public function broadcastWith(): array
    {
        return [
            ...BroadcastPayload::forMessage($this->message),

            // Envelope: namespaced so they can never collide with message fields
            'notification_id' => $this->id,
            'type' => $this->broadcastType(),
        ];
    }

    private function preview(): string
    {
        if (blank($this->message->message) && $this->message->blocks === null && Features::enabled(Features::files())) {
            $hasFiles = $this->message->relationLoaded('files')
                ? $this->message->files->isNotEmpty()
                : $this->message->files()->exists();

            if ($hasFiles) {
                return 'Attachment';
            }
        }

        return $this->message->message ?? '';
    }
}

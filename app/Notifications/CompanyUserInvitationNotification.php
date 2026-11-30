<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CompanyUserInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $companyName,
        private readonly \DateTimeInterface $expiresAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('app.frontend_url'), '/')
            .'/accept-invitation?token='.rawurlencode($this->token);

        return (new MailMessage)
            ->subject('دعوة لتفعيل حسابك في '.$this->companyName)
            ->greeting('مرحباً '.$notifiable->name)
            ->line('تم إنشاء حساب لك في '.$this->companyName.'.')
            ->line('استخدم الرابط أدناه لتعيين كلمة مرورك وتفعيل الحساب.')
            ->action('تفعيل الحساب', $url)
            ->line('تنتهي صلاحية الرابط في '.$this->expiresAt->format('Y-m-d H:i').' UTC.')
            ->line('إذا لم تطلب هذا الحساب، يمكنك تجاهل الرسالة.');
    }
}

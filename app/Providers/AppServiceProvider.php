<?php

namespace App\Providers;

use App\Http\Controllers\CookieConsentController;
use App\Models\User;
use App\Support\CookieConsent;
use App\Support\SiteSettings;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrap();

        // Se deploy/route cache non espone ancora POST /cookie/consent, evita 404 sul banner.
        $this->app->booted(function () {
            if (! Route::has('cookie.consent.store')) {
                Route::middleware('web')
                    ->post('/cookie/consent', [CookieConsentController::class, 'store'])
                    ->name('cookie.consent.store');
            }
        });

        View::composer('layouts.app', function ($view) {
            $pending = 0;
            if (Auth::check() && Auth::user()->isAdmin()) {
                $pending = User::nonAdmin()->where('abilitato', 3)->count();
            }
            $view->with('adminPendingUsersCount', $pending);

            // Feature flags globali (nascondi/attiva sezioni dal pannello admin).
            $view->with('featureMercatinoEnabled', SiteSettings::getBool('feature.mercatino', true));
            $view->with('featureChatSalottinoEnabled', SiteSettings::getBool('feature.chat_salottino', true));
            $view->with('featureAlbumsFotoEnabled', SiteSettings::getBool('feature.albums_foto', true));
            $view->with('featureChatReplyEmailUsersEnabled', SiteSettings::getBool('feature.chat_reply_email_users', true));
            // Decorazione natalizia (slitta animata): disattivata di default, la attiva l'admin.
            $view->with('featureSantaSleighEnabled', SiteSettings::getBool('feature.santa_sleigh', false));
            // Festone "Buon Anno": interruttore separato da quello natalizio.
            $view->with('featureNewYearBannerEnabled', SiteSettings::getBool('feature.new_year_banner', false));
        });

        // Dashboard admin: serve mostrare lo stato dei toggle (oltre al layout).
        View::composer('admin.dashboard', function ($view) {
            $view->with('featureMercatinoEnabled', SiteSettings::getBool('feature.mercatino', true));
            $view->with('featureChatSalottinoEnabled', SiteSettings::getBool('feature.chat_salottino', true));
            $view->with('featureAlbumsFotoEnabled', SiteSettings::getBool('feature.albums_foto', true));
            $view->with('featureChatReplyEmailUsersEnabled', SiteSettings::getBool('feature.chat_reply_email_users', true));
            $view->with('featureSantaSleighEnabled', SiteSettings::getBool('feature.santa_sleigh', false));
            $view->with('featureNewYearBannerEnabled', SiteSettings::getBool('feature.new_year_banner', false));
            $view->with('featureEpiphanyEnabled', SiteSettings::getBool('feature.epiphany', false));
            $view->with('voteReminderTooltipEnabled', SiteSettings::getBool('feature.vote_reminder_tooltip', true));
            $view->with('voteReminderTooltipDuration', (int) SiteSettings::get('site.vote_reminder_tooltip_duration', 7));
            $view->with('featureSeasonalBannerEnabled', SiteSettings::getBool('feature.seasonal_banner', false));
            $view->with('featureSeasonalBannerExternal', SiteSettings::getBool('feature.seasonal_banner_external', false));
            $view->with('seasonalBannerMessage', (string) SiteSettings::get('site.seasonal_banner_message', ''));
        });

        // Festone "Buon Anno": serve direttamente nella vista della home (events.index),
        // non solo nel layout, perché il festone è nel contenuto della pagina, non nel layout.
        View::composer('events.index', function ($view) {
            $view->with('featureSantaSleighEnabled', SiteSettings::getBool('feature.santa_sleigh', false));
            $view->with('featureNewYearBannerEnabled', SiteSettings::getBool('feature.new_year_banner', false));
            $view->with('featureEpiphanyEnabled', SiteSettings::getBool('feature.epiphany', false));
            // Banner a scorrimento: acceso = visibile solo agli utenti registrati (loggati).
            // "Banner Esterno" (default spento) lo mostra in piu' anche ai visitatori non registrati.
            $seasonalBannerEnabled = SiteSettings::getBool('feature.seasonal_banner', false);
            $seasonalBannerExternal = SiteSettings::getBool('feature.seasonal_banner_external', false);
            $seasonalBannerMessage = (string) SiteSettings::get('site.seasonal_banner_message', '');
            $seasonalBannerVisible = $seasonalBannerEnabled
                && trim($seasonalBannerMessage) !== ''
                && (Auth::check() || $seasonalBannerExternal);
            $view->with('seasonalBannerHtml', $seasonalBannerVisible ? $seasonalBannerMessage : '');
        });

        // Contenuti esterni (es. Google Maps iframe).
        Blade::if('externalmedia', function () {
            $request = request();
            return CookieConsent::hasCategory($request, CookieConsent::CAT_EXTERNAL_MEDIA);
        });

        // Variabile comoda per mostrare/nascondere il banner
        View::composer('*', function ($view) {
            $view->with('cookieBannerShouldShow', CookieConsent::shouldShowBanner(request()));
        });
    }
}

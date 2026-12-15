<?php

namespace App\Http\Controllers;

use App\Models\InstagramAccount;
use App\Services\Instagram\AssetLinks;
use App\Services\Instagram\MediaStream;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InstagramMediaProxyController extends Controller
{
    public function __invoke(Request $request, MediaStream $stream): Response
    {
        abort_if($request->getQueryString() !== null, 400);
        $account = InstagramAccount::where('slot', InstagramAccount::SLOT)
            ->where('provider', $request->route('provider'))->where('instagram_user_id', $request->route('account'))->firstOrFail();
        abort_unless($account->connectionStatus() === 'connected', 404);
        $video = false;
        if ($request->route('media') === null) {
            $url = $account->profile_picture_url;
        } else {
            $post = $account->activeMedia()->where('media_id', $request->route('media'))->firstOrFail();
            $asset = $request->route('child') === null ? $post : $post->children()->where('media_id', $request->route('child'))->firstOrFail();
            $original = $request->route('variant') === 'original';
            $url = $original ? $asset->media_url : $asset->thumbnail_url;
            $video = $original && $asset->media_type === 'VIDEO';
        }
        abort_unless($url, 404);
        abort_unless(hash_equals(AssetLinks::version($url), $request->route('version')), 410, 'Refresh this Instagram asset.');

        return $stream->respond($request, $url, $video);
    }
}

<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\WorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ArgoSpaceController extends Controller
{
    public function staff(Request $request, WorkspaceAccess $access): Response
    {
        $id = (int) $request->attributes->get('staff')->id;
        app()->setLocale($request->query('lang') === 'en' ? 'en' : 'ar');
        $grants = $access->summary($id);
        abort_if(empty($grants), 403);

        return $this->renderSpace($request, 'staff', $grants);
    }

    public function owner(Request $request): Response
    {
        return $this->renderSpace($request, 'owner', []);
    }

    private function renderSpace(Request $request, string $area, array $grants): Response
    {
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($locale);

        return response()->view('argo-space.home', [
            'workspaceRole' => $area,
            'workspaceUser' => $request->attributes->get($area),
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'grants' => $grants,
        ])->header('Cache-Control', 'private, no-store');
    }
}

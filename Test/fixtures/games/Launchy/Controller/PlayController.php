<?php
namespace Kanboard\Plugin\Launchy\Controller;

class PlayController extends \Kanboard\Controller\BaseController
{
    public function show(): void {}

    private function hidden(): void {}
}

interface InterfaceController
{
    public function show(): void;
}

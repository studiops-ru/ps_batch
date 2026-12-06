<?php
namespace PsBatch\Oc\Admin;

use PsBatch\Oc\Base;

class Events extends Base
{
    public function menu(&$route, &$data)
    {
        if (empty($data['menus']) || !is_array($data['menus']) || !$this->kernel()->enabled() || !$this->can('access', 'tool')) {
            return null;
        }
        $this->lang();
        foreach ($data['menus'] as &$menu) {
            if (isset($menu['id']) && $menu['id'] === 'menu-catalog') {
                $menu['children'][] = ['name' => $this->t('menu_title'), 'href' => $this->adminLink('tool'), 'children' => []];
                break;
            }
        }
        unset($menu);
        return null;
    }

    public function userGroupChanged(&$route, &$args, &$output)
    {
        $id = strpos((string)$route, 'addUserGroup') !== false ? (int)$output : (isset($args[0]) ? (int)$args[0] : 0);
        if ($id > 0) {
            $this->kernel()->schema()->syncPermissions($id);
        }
        return null;
    }
}

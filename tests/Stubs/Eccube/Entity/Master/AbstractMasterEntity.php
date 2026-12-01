<?php

namespace Eccube\Entity\Master;

class AbstractMasterEntity
{
    private $id;
    private $name;
    private $sort_no;

    public function getId() { return $this->id; }
    public function setId($id) { $this->id = $id; return $this; }
    public function getName() { return $this->name; }
    public function setName($name) { $this->name = $name; return $this; }
    public function getSortNo() { return $this->sort_no; }
    public function setSortNo($sort_no) { $this->sort_no = $sort_no; return $this; }
}

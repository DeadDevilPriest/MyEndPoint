<?php
interface Controller{
    public Response handle(Request $request, Route $route, Kontext $kontext);
}
?>
<?php
namespace Gateway\Http;

final class Kernal{
    private string $projektOrdner;
    private Config $config;
    private PluginFinder $finder;
    private ConnectionManager $verbindungen;
    private DriverFactory $treiber;
    private CodecRegistry $codecs;
    
    public Response handle(Request $request){
        try {
        } catch {
            ErrorHandler error = e;
            return error;
        }
    }

    private void konfigurieren(){
        try {
            ConfigLoader::load();
            ConfigValidator::validate();
        } catch {
            ConfigFehler::fehler();
        }
    }

    private void verdrahten(){
        finder = PluginFinder();
        verbindungen = ConnectionManager();
        schema = SchemaCache();
        treiber = DriverFactory();
        codecs = CodecRegistry();
    }

    private Kontext sicherheit(Request $request, Route $route){
        SecurityCore::noetig();
        kontext = Kontext::anonym();
        return kontext;
    }

    private Controller controllerFuer(Route $route){
        switch($route){
            case "...":
                
        }
    }
}
?>
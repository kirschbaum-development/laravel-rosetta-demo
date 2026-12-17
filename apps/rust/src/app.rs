use laravel::Application;
use laravel::foundation::ApplicationBuilder;

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_routing(|routing, _| {
            routing.health("/up");
        })
        .with_migrations(migrations())
        .with_schema(laravel::db::schema!("database/schema"))
}

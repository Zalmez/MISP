#:package Aspire.Hosting.AppHost@17.0.2
#:package Aspire.Hosting.Dotnet@17.0.2
#:package Aspire.Hosting.MySql@17.0.2
#:package Aspire.Hosting.PostgreSQL@17.0.2
#:package Aspire.Hosting.Redis@17.0.2

var builder = DistributedApplication.CreateBuilder(args);

// "mariadb" (default) or "postgres": the database MISP connects to
var dbEngine = builder.Configuration["MISP_DB_ENGINE"] ?? "mariadb";

// MISP speaks plain Redis
#pragma warning disable ASPIRECERTIFICATES001
var redis = builder.AddRedis("redis")
    .WithoutHttpsCertificate()
    .WithLifetime(ContainerLifetime.Persistent);
#pragma warning restore ASPIRECERTIFICATES001
var redisPassword = redis.Resource.PasswordParameter!;

var misp = builder.AddDockerfile("misp", "build/aspire")
    .WithBindMount(".", "/var/www/MISP")
    .WithVolume("misp-venv", "/opt/misp-venv")
    .WithHttpEndpoint(targetPort: 80)
    .WithExternalHttpEndpoints()
    .WithHttpHealthCheck("/users/login")
    .WithOtlpExporter(OtlpProtocol.HttpProtobuf)
    .WithEnvironment("MISP_DB_ENGINE", dbEngine)
    .WithEnvironment("MISP_DB_NAME", "misp")
    .WithEnvironment("MISP_SETTING_MISP__redis_host", redis.Resource.Host)
    .WithEnvironment("MISP_SETTING_MISP__redis_port", redis.Resource.Port)
    .WithEnvironment("MISP_SETTING_MISP__redis_password", redisPassword)
    .WithEnvironment(
        "MISP_SETTING_SimpleBackgroundJobs__redis_host", redis.Resource.Host)
    .WithEnvironment(
        "MISP_SETTING_SimpleBackgroundJobs__redis_port", redis.Resource.Port)
    .WithEnvironment(
        "MISP_SETTING_SimpleBackgroundJobs__redis_password", redisPassword)
    .WaitFor(redis);

if (dbEngine == "postgres")
{
    var postgres = builder.AddPostgres("postgres")
        .WithDataVolume()
        .WithLifetime(ContainerLifetime.Persistent);
    var postgresMisp = postgres.AddDatabase("misp-postgres", "misp");

    misp.WithEnvironment("MISP_DB_HOST", postgres.Resource.Host)
        .WithEnvironment("MISP_DB_PORT", postgres.Resource.Port)
        .WithEnvironment("MISP_DB_USER", postgres.Resource.UserNameReference)
        .WithEnvironment(
            "MISP_DB_PASSWORD", postgres.Resource.PasswordParameter)
        .WaitFor(postgresMisp);
}
else
{
    var mariadb = builder.AddMySql("mariadb")
        .WithImage("library/mariadb", "10.11")
        .WithArgs(
            "--character-set-server=utf8mb4",
            "--collation-server=utf8mb4_unicode_ci")
        .WithDataVolume()
        .WithLifetime(ContainerLifetime.Persistent);
    var mariadbMisp = mariadb.AddDatabase("misp-mariadb", "misp");

    misp.WithEnvironment("MISP_DB_HOST", mariadb.Resource.Host)
        .WithEnvironment("MISP_DB_PORT", mariadb.Resource.Port)
        .WithEnvironment("MISP_DB_USER", "root")
        .WithEnvironment(
            "MISP_DB_PASSWORD", mariadb.Resource.PasswordParameter)
        .WaitFor(mariadbMisp);
}

builder.Build().Run();
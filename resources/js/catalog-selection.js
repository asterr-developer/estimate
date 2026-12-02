export function typicalServices(services) {
    const preferred = services.filter(item => /аудит|проектирован|дизайн|в[её]рстк/i.test(item.name));
    return (preferred.length ? preferred : services).slice(0, 3);
}
